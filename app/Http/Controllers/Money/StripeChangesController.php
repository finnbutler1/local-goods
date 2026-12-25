<?php

namespace App\Http\Controllers\Money;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\MerchantPayout;
use App\Models\MoneyCheck;
use App\Models\PayoutRepayment;
use App\Models\StripeChange;
use App\Models\StripeMovement;
use App\Models\StripeShortfallSettlement;
use App\Services\Forms\FormResults;
use App\Services\Payments\OpenShortfalls;
use App\Services\Payments\PayAgain;
use App\Services\Payments\RecordFromStripe;
use App\Services\Payments\ShortfallSettlements;
use App\Services\Payments\StripeReconciliation;
use App\Services\Payments\TransferGate;
use App\Services\Solvency\SolvencyRefused;
use App\Support\Confirmations;
use App\Support\CurrentOrganization;
use App\Support\Money;
use App\Support\StripeMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stripe Changes (ADR 0051): money Stripe moved that the app did not ask for,
 * and what a person still has to do about it. The platform admin sees all of
 * it and is the only one who can press anything (gate settle-stripe-changes,
 * on every POST route here; the services check again). A BID admin sees its
 * own district and a judge the demo district, both without anything about
 * Local Goods' own money.
 *
 * Every button is for one exact amount, worked out from the ledger or Stripe
 * and never typed, and is refused if that amount changed since the page was
 * opened. Opening the page only reads.
 */
class StripeChangesController extends Controller
{
    private const DONE_SHOWN = 20;

    public function __construct(private ShortfallSettlements $settlements, private PayAgain $payAgain, private RecordFromStripe $records) {}

    public function show(Request $request, CurrentOrganization $current, StripeReconciliation $reconciliation, TransferGate $gate): View
    {
        $platform = $request->user()->hasRole(Role::PlatformAdmin);
        $district = $current->listDistrict();

        return view('money.stripe-changes', [
            'platform' => $platform,
            'district' => $district,
            'may' => $request->user()->can('settle-stripe-changes'),
            'missing' => $this->missing($platform, $district?->id),
            'owed' => $this->owedAgain($district?->id, $gate),
            // Read from Stripe now, for the platform admin only; everyone else gets the last daily check's count.
            'report' => $report = $platform ? $reconciliation->report() : null,
            'unrecorded' => $platform ? RecordFromStripe::groups($report['unrecorded']) : collect(),
            'lastCheck' => $request->user()->isReadOnly() ? MoneyCheck::latestFinished() : null,
            'done' => $this->done($platform, $district?->id),
        ]);
    }

    public function collect(Request $request, StripeChange $stripeChange): Response
    {
        return $this->settle($request, $stripeChange, StripeShortfallSettlement::COLLECT);
    }

    public function cover(Request $request, StripeChange $stripeChange): Response
    {
        return $this->settle($request, $stripeChange, StripeShortfallSettlement::COVER);
    }

    public function payAgain(Request $request, MerchantPayout $merchantPayout): Response
    {
        $payout = $merchantPayout;
        $data = $request->validateWithBag('payout'.$payout->id, self::reasonRules() + ['owed_cents' => ['required', 'integer', 'min:1']]);
        if ($ask = Confirmations::payAgain($payout, (int) $data['owed_cents'])->unconfirmed($request)) {
            return $ask;
        }
        $back = $this->back('payout-'.$payout->id);

        try {
            $again = $this->payAgain->pay($payout, (int) $data['owed_cents'], $data['reason'], $request->user(), $data['request_key']);
        } catch (InvalidArgumentException|SolvencyRefused $e) {
            return $back->withInput()->with('error', $e->getMessage());
        }
        $before = $again->wasRecentlyCreated ? '' : FormResults::SENT_BEFORE;
        $again = $again->payout;
        $what = Money::format($again->amount_cents).' to '.$again->merchant->name;

        return $back->with(...match ($again->status) {
            MerchantPayout::STATUS_SENT => ['status', 'Paid '.$what.' again: Stripe test-mode transfer '.$again->stripe_transfer_id.'.'.$before],
            MerchantPayout::STATUS_FAILED => ['error', 'Stripe refused the payment of '.$what.', so it is still owed: '.$again->failure_reason.$before],
            default => ['notice', 'The payment of '.$what.' is saved, but Stripe has not confirmed it yet. It is still owed until then, and can never be sent twice. Retry owed transfers on Reconciliation tries it again.'.$before],
        });
    }

    public function record(Request $request): Response
    {
        $data = $request->validate([
            'stripe_id' => ['required', 'string', 'max:255', 'regex:/^(pi|tr)_\w+$/'],
            'shown' => ['required', 'string', 'max:5000', 'regex:/^\w+=-?\d+(,\w+=-?\d+)*$/'],
        ]);
        if ($ask = Confirmations::recordFromStripe($data['stripe_id'], $data['shown'])->unconfirmed($request)) {
            return $ask;
        }

        try {
            $done = $this->records->record($data['stripe_id'], $data['shown'], $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->back('not-recorded')->with('error', $e->getMessage());
        }

        return $this->back('not-recorded')->with(...$done['flagged']
            ? ['error', 'Something about it doesn\'t add up, so that part is not in the ledger. A person must look at '.$data['stripe_id'].' in Stripe.']
            : ['status', 'Recorded in the ledger from Stripe. Nothing was sent to Stripe.']);
    }

    private function settle(Request $request, StripeChange $change, string $method): Response
    {
        $field = $method.'_cents';
        $data = $request->validateWithBag('change'.$change->id, self::reasonRules() + [
            $field => ['required', 'integer', 'min:1'],
            'open_cents' => ['required', 'integer', 'min:1'],
        ]);
        $cents = (int) $data[$field];
        if ($ask = Confirmations::settleShortfall($change, $method, $cents)->unconfirmed($request)) {
            return $ask;
        }
        $back = $this->back('change-'.$change->id);

        try {
            // The amount is worked out, never typed. The same form sent twice finds its own decision in settle().
            if (StripeShortfallSettlement::where('request_key', $data['request_key'])->doesntExist() && ($most = $this->settlements->most($change, $method)) !== $cents) {
                throw new InvalidArgumentException($most === 0 ? $this->settlements->whyNone($change, $method).' Nothing was settled.'
                    : 'The amount has changed since you opened the page (now '.Money::format($most).'). Review it again; nothing was settled.');
            }
            $settled = $this->settlements->settle($change, $method, $cents, $data['reason'], $request->user(), (int) $data['open_cents'], $data['request_key']);
        } catch (InvalidArgumentException|SolvencyRefused $e) {
            return $back->withInput()->with('error', $e->getMessage());
        }
        $left = OpenShortfalls::of($change->id)['open'];

        return $back->with('status', Money::format($settled->amount_cents).($settled->method === StripeShortfallSettlement::COLLECT ? ' collected from the employer\'s unspent credits. ' : ' covered from fees Local Goods has earned. ')
            .($left > 0 ? Money::format($left).' of it is still missing.' : 'Nothing is missing for it any more.').($settled->wasRecentlyCreated ? '' : FormResults::SENT_BEFORE));
    }

    private static function reasonRules(): array
    {
        return ['reason' => ['required', 'string', 'min:5', 'max:500'], 'request_key' => ['required', 'uuid']];
    }

    private function back(string $anchor): RedirectResponse
    {
        return redirect()->to(route('stripe-changes').'#'.$anchor);
    }

    /** Refunds and disputes the ledger couldn't take back in full, with how each could be settled now. */
    private function missing(bool $platform, ?int $districtId): Collection
    {
        $open = OpenShortfalls::byChange();

        return StripeChange::whereKey(array_keys($open))->with('creditPurchase.employer')
            // A refunded BID program fee is Local Goods' own money.
            ->when(! $platform, fn ($q) => $q->whereHas('creditPurchase.employer', fn ($e) => $e->where('district_id', $districtId)))
            ->orderBy('id')->get()->map(fn (StripeChange $change) => [
                'change' => $change,
                'open' => $open[$change->id],
                'took' => -(int) $change->movements()->whereIn('type', StripeMovement::PAYMENT_TYPES)->sum('amount_cents'),
                // How much Local Goods has earned is for the platform admin only.
                'options' => ! $platform ? [] : collect(StripeShortfallSettlement::METHODS)->mapWithKeys(fn ($method) => [$method => [
                    'most' => $most = $this->settlements->most($change, $method),
                    'why' => $most > 0 ? null : $this->settlements->whyNone($change, $method),
                ]])->all(),
            ]);
    }

    /** Payouts reversed in the Dashboard with something still owed, or on its way again. */
    private function owedAgain(?int $districtId, TransferGate $gate): Collection
    {
        return MerchantPayout::stripe()->where(fn ($q) => $q->whereNotNull('reversed_at')->orWhere('status', MerchantPayout::STATUS_REVERSED))
            ->when($districtId !== null, fn ($q) => $q->whereHas('merchant', fn ($m) => $m->where('district_id', $districtId)))
            ->with(['merchant', 'paidAgain.payout', 'paidAgain.decidedBy'])->orderBy('id')->get()
            ->map(fn (MerchantPayout $payout) => [
                'payout' => $payout,
                'sale' => $sale = $payout->sale(),
                'owed' => $owed = PayAgain::owedCents($payout),
                'sending' => $payout->paidAgain->first(fn (PayoutRepayment $r) => $r->isOpen() && in_array($r->payout->status, MerchantPayout::UNSENT_STATUSES, true)),
                'why' => $owed === 0 ? null : match (true) {
                    ! StripeMode::active() => 'Payments aren\'t available right now.',
                    $sale === null || ! $gate->allows($sale) => 'The fraud gate doesn\'t allow this sale to be paid.',
                    ! $payout->merchant->isApprovedAndLive() => 'This merchant is no longer an approved, live merchant.',
                    ! $payout->merchant->isStripeOnboarded() => 'Stripe says this merchant\'s account can\'t receive money right now.',
                    default => null,
                },
            ])->filter(fn ($row) => $row['owed'] > 0 || $row['sending'] !== null)->values();
    }

    /** What platform admins decided, newest first. */
    private function done(bool $platform, ?int $districtId): Collection
    {
        $settled = StripeShortfallSettlement::with(['decidedBy', 'change.creditPurchase.employer'])
            // Covering uses fees Local Goods earned: its own money.
            ->when(! $platform, fn ($q) => $q->where('method', StripeShortfallSettlement::COLLECT)
                ->whereHas('change.creditPurchase.employer', fn ($e) => $e->where('district_id', $districtId)))
            ->latest('id')->take(self::DONE_SHOWN)->get()->map(fn ($s) => ['at' => $s->created_at, 'cents' => $s->amount_cents, 'by' => $s->decidedBy, 'reason' => $s->reason,
                'what' => $s->method === StripeShortfallSettlement::COLLECT ? 'Collected from '.$s->change->creditPurchase->employer->name : 'Covered by Local Goods',
                'about' => $s->change->creditPurchase?->reference ?? 'BID program fee']);
        $paid = PayoutRepayment::with(['decidedBy', 'payout', 'reversedPayout.merchant'])->whereNotNull('sent_at')
            ->when(! $platform, fn ($q) => $q->whereHas('reversedPayout.merchant', fn ($m) => $m->where('district_id', $districtId)))
            ->latest('id')->take(self::DONE_SHOWN)->get()->map(fn ($r) => ['at' => $r->sent_at, 'cents' => $r->payout->amount_cents, 'by' => $r->decidedBy, 'reason' => $r->reason,
                'what' => 'Paid '.$r->reversedPayout->merchant->name.' again', 'about' => 'Sale #'.$r->reversedPayout->sale()?->id]);
        $recorded = ! $platform ? collect() : StripeMovement::with(['recordedBy', 'change.creditPurchase', 'change.merchantPayout.merchant'])->where('recorded_via', StripeMovement::VIA_ADMIN)
            ->latest('id')->take(self::DONE_SHOWN)->get()->map(fn ($m) => ['at' => $m->created_at, 'cents' => abs($m->amount_cents), 'by' => $m->recordedBy, 'reason' => null,
                'what' => 'Recorded from Stripe: '.str_replace('_', ' ', $m->change->kind), 'about' => $m->change->creditPurchase?->reference ?? $m->change->merchantPayout?->merchant->name ?? $m->change->stripe_id]);

        return $settled->toBase()->concat($paid)->concat($recorded)->sortByDesc('at')->take(self::DONE_SHOWN)->values();
    }
}
