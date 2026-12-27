<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\OperatingAccount;
use App\Models\OperatingSweep;
use App\Services\Audit\AuditLog;
use App\Services\Payments\DemoMerchantStripeSetup;
use App\Services\Payments\MerchantPayouts;
use App\Services\Payments\OperatingAccountSetup;
use App\Services\Payments\OperatingSweeps;
use App\Services\Payments\PaymentsBlocked;
use App\Services\Payments\StripeFunding;
use App\Services\Payments\StripeGatewayException;
use App\Services\Payments\StripeReconciliation;
use App\Support\StripeMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Platform admin: does the ledger agree with Stripe? Stripe-funded activity
 * only (ADR 0015). Opening the page only reads from Stripe; "Retry owed
 * transfers" sends Stripe-channel payouts that are still owed, and
 * "Connect demo merchants to Stripe" gives the fictional demo merchants with
 * no login a test account (DemoMerchantStripeSetup). "Create the Local
 * Goods Operating account" makes the account for Local Goods' own money
 * (OperatingAccountSetup, ADR 0034).
 */
class ReconciliationController extends Controller
{
    public function index(Request $request, StripeReconciliation $reconciliation, DemoMerchantStripeSetup $setup): View
    {
        return view('admin.reconciliation', [
            'report' => $reconciliation->report(),
            // Display only (ADR 0026): sent Stripe transfers split by how the customer paid. Not part of the check.
            'transfersByChannel' => MerchantPayout::query()->join('redemptions', 'redemptions.id', '=', 'merchant_payouts.redemption_id')
                ->where('merchant_payouts.status', MerchantPayout::STATUS_SENT)
                ->groupBy('redemptions.channel')
                ->selectRaw('redemptions.channel as channel, count(*) as transfers, sum(merchant_payouts.amount_cents) as cents')
                ->get()->keyBy('channel'),
            'demoMerchants' => DemoMerchantStripeSetup::demoMerchants(),
            'demoProgress' => $setup->progress(),
            'operatingAccount' => OperatingAccount::current(),
            // Set only by the redirect after a step that left work to do.
            'continueRound' => $request->has('connecting') ? $request->integer('connecting') : null,
        ]);
    }

    /**
     * One demo merchant per request (DemoMerchantStripeSetup::step), then
     * back to the page, which presses again by itself (data-auto-submit)
     * until all are done. Without JavaScript the person presses Continue.
     * `round` counts the automatic presses, so a merchant Stripe is slow to
     * confirm can never make the page loop forever.
     */
    public function connectDemoMerchants(Request $request, DemoMerchantStripeSetup $setup): RedirectResponse
    {
        $progress = $setup->progress();
        if ($progress['done'] < $progress['total']) {
            $this->audit($request, AuditAction::DemoMerchantsConnected, $progress);
        }
        try {
            $step = $setup->step((string) $request->ip());
        } catch (StripeGatewayException $e) {
            return redirect()->to(route('admin.reconciliation').'#demo-merchants')
                ->with('error', $e->getMessage().' Press Continue to try that merchant again; nothing is duplicated.');
        }

        if ($step['done'] < $step['total']) {
            $round = $request->integer('round') + 1;
            $auto = $step['merchant'] !== null && $round < 2 * $step['total'];

            return redirect()->to(route('admin.reconciliation', $auto ? ['connecting' => $round] : []).'#demo-merchants')
                ->with('notice', "{$step['done']} of {$step['total']} demo merchants connected".($auto ? ', continuing…' : '. Press Continue connecting to go on.'));
        }

        return redirect()->to(route('admin.reconciliation').'#demo-merchants')->with('status',
            "All {$step['total']} demo merchants are connected to Stripe (test mode). Stripe turns on their payouts within a minute or so; their status updates by itself.");
    }

    public function createOperatingAccount(Request $request, OperatingAccountSetup $setup): RedirectResponse
    {
        // Pressed again it only asks Stripe how the account is doing: nothing to record.
        if (StripeMode::active() && OperatingAccount::current()?->stripe_account_id === null) {
            $this->audit($request, AuditAction::OperatingAccountCreated);
        }
        try {
            $account = $setup->create((string) $request->ip());
        } catch (StripeGatewayException $e) {
            return redirect()->to(route('admin.reconciliation').'#operating-account')
                ->with('error', $e->getMessage().' Press it again to try once more; nothing is duplicated.');
        }

        return redirect()->to(route('admin.reconciliation').'#operating-account')->with('status', $account->transfers_active
            ? 'Local Goods Operating is set up in Stripe (test mode) and can receive sweeps.'
            : 'Local Goods Operating is set up in Stripe (test mode). Stripe is still turning on transfers; press the button again in a minute to check.');
    }

    public function retry(Request $request, MerchantPayouts $payouts, OperatingSweeps $sweeps): RedirectResponse
    {
        if (! StripeMode::active()) {
            return redirect()->route('admin.reconciliation')->with('error', StripeMode::blocked() ? PaymentsBlocked::MESSAGE.' What is owed stays owed.' : 'Stripe test mode is off on this server, so there is nothing to send.');
        }

        $this->audit($request, AuditAction::OwedTransfersRetried);
        // Sales cleared while payments were blocked (ADR 0051): matched to Stripe money first, if there is any for them now.
        foreach (StripeFunding::employersWaiting() as $employerId) {
            $payouts->sendWaitingFor($employerId);
        }

        $totals = ['sent' => 0, 'failed' => 0, 'waiting' => 0];
        foreach (Merchant::orderBy('id')->get() as $merchant) {
            foreach ($payouts->send($merchant) as $key => $count) {
                $totals[$key] += $count;
            }
        }

        // A sweep to Local Goods Operating whose answer was unclear (ADR 0034): Stripe is asked what it has before anything is sent (ADR 0048).
        $swept = '';
        foreach (OperatingSweep::where('status', OperatingSweep::STATUS_PENDING)->get() as $sweep) {
            $swept = ' Sweep to Local Goods Operating: '.match ($sweeps->send($sweep)->status) {
                OperatingSweep::STATUS_SENT => 'sent.', OperatingSweep::STATUS_FAILED => 'refused by Stripe, nothing left the customer funds account.', default => 'still not confirmed.',
            };
        }

        return redirect()->route('admin.reconciliation')->with('status',
            "Sent {$totals['sent']}. Still not sent: {$totals['failed']} refused or unreachable, {$totals['waiting']} waiting (onboarding not finished, or being sent right now).".$swept);
    }

    /** Written before Stripe is asked for anything: no line, nothing sent (ADR 0056). */
    private function audit(Request $request, AuditAction $action, array $details = []): void
    {
        DB::transaction(fn () => AuditLog::record($action, $request->user(), null, $details));
    }
}
