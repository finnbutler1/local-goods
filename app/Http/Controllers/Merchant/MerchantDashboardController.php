<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\CreditLedgerEntry;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Services\CompletedRefunds;
use App\Services\EmployerProgram;
use App\Services\MerchantTaxSummary;
use App\Services\PayCodes;
use App\Services\Reviews\PaymentDecisions;
use App\Support\CurrentOrganization;
use App\Support\MerchantFee;
use App\Support\MerchantSales;
use App\Support\ShowMore;
use App\Support\StripeMode;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * What a merchant sees: Local Goods redemptions at their business, what they
 * are owed (cleared redemptions only; held ones are not owed until a person
 * clears them), split into owed through Stripe test mode and owed simulated
 * (ADR 0015), Stripe onboarding, payouts, and taking a payment in person
 * with the customer's pay code (ADR 0026), and the DC sales tax on cleared
 * menu orders for their records (ADR 0027). Customers are
 * shown by initials only (ADR 0014). A judge sees the demo merchant.
 */
class MerchantDashboardController extends Controller
{
    /** Redemptions listed before "Show all". */
    public const RECENT = ShowMore::CAP;

    public function __invoke(Request $request): View
    {
        $merchant = $request->user()->isReadOnly()
            ? CurrentOrganization::demoMerchant()
            : $request->user()->merchant;

        if ($merchant === null) {
            return view('dashboards.merchant', ['merchant' => null]);
        }

        // Pay in person (ADR 0026): the code just looked up, while it's still live, or the payment just confirmed.
        app(PayCodes::class)->expireStale();
        $lookedUp = PayCode::with('employee')->where('merchant_id', $merchant->id)->where('status', PayCode::STATUS_ACTIVE)
            ->find($request->session()->get(PayCodeController::SESSION_KEY));

        $payResult = $merchant->redemptions()->with(['employee', 'items', 'decision'])->find($request->session()->get(PayCodeController::RESULT_KEY));

        [$monthStart] = EmployerProgram::month();
        // The "Redemptions received" rows; the sale pop-up reads the same query (SaleAlert).
        $redemptions = MerchantSales::received($merchant);

        return view('dashboards.merchant', [
            'merchant' => $merchant,
            // Approved and not live yet (ADR 0031), also once its application has been deleted.
            'joining' => Merchant::settingUp()->whereKey($merchant->id)->exists(),
            'lookedUp' => $lookedUp,
            // The Local Goods merchant fee now (ADR 0029); each redemption shows its own snapshot.
            'fee' => MerchantFee::current(),
            'payResult' => $payResult,
            'decided' => PaymentDecisions::ofMerchant($merchant)->recent(),
            // Held in-person payments stay here with "Cancel this payment" until a BID admin decides (ADR 0026).
            'heldAtCounter' => (clone $redemptions)->with(['employee', 'items'])->where('channel', Redemption::CHANNEL_IN_PERSON)
                ->where('status', Redemption::STATUS_UNDER_REVIEW)->latest()->latest('id')->get(),
            'owedCents' => $merchant->payableCents(),
            'owedStripeCents' => $merchant->owedViaStripeCents(),
            'owedSimulatedCents' => $merchant->owedSimulatedCents(),
            'stripe' => StripeMode::active(),
            'paymentsBlocked' => StripeMode::blocked(),
            'canOnboard' => StripeMode::active() && ! $request->user()->isReadOnly(),
            'heldCents' => (int) (clone $redemptions)->where('status', Redemption::STATUS_UNDER_REVIEW)->sum('amount_cents'),
            'heldCount' => (clone $redemptions)->where('status', Redemption::STATUS_UNDER_REVIEW)->count(),
            'monthCents' => (int) (clone $redemptions)->where('status', Redemption::STATUS_APPROVED)->where('created_at', '>=', $monthStart)->sum('amount_cents'),
            // Refunds that completed this month (DC time), whatever month the sale was, like the BID impact figures (ADR 0028).
            'monthRefundedCents' => (int) CompletedRefunds::rows($monthStart)->where('merchant_id', $merchant->id)->sum('cents'),
            'monthVisits' => (clone $redemptions)->where('status', Redemption::STATUS_APPROVED)->where('created_at', '>=', $monthStart)->count(),
            // Less what was reversed in the Stripe Dashboard and is owed again (ADR 0051).
            'paidOutCents' => (int) $merchant->payouts()->whereIn('status', MerchantPayout::WENT_OUT_STATUSES)->sum('amount_cents')
                - (int) $merchant->ledgerEntries()->where('type', CreditLedgerEntry::TYPE_PAYOUT_REVERSED)->sum('amount_cents'),
            'taxSummary' => MerchantTaxSummary::for($merchant),
            'received' => (clone $redemptions)->with(['employee', 'decision', 'stripePayout', 'items', 'latestCorrection', 'demoActivity'])->latest()->latest('id')
                ->when(! $request->boolean('all'), fn ($q) => $q->take(self::RECENT))->get(),
            'receivedCount' => (clone $redemptions)->count(),
            'showAll' => $request->boolean('all'),
            // Stripe rows carry their redemption, so each shows its path (ADR 0016).
            'payouts' => $merchant->payouts()->with(['redemption.employee', 'redemption.decision', 'redemption.stripePayout', 'latestCorrection'])->latest('id')
                ->when(! $request->boolean('all_payouts'), fn ($q) => $q->take(ShowMore::CAP))->get(),
            'payoutsCount' => $merchant->payouts()->count(),
            'showAllPayouts' => $request->boolean('all_payouts'),
        ]);
    }
}
