<?php

namespace App\Services\Reports;

use App\Models\Correction;
use App\Models\CorrectionAction;
use App\Models\CreditLedgerEntry as E;
use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Services\Payments\StripeCheckout;
use App\Support\PurchaseStory;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * An employer's money with Local Goods (ADR 0061): what it paid, what went
 * back, and every purchase, also the pending and cancelled ones. The totals
 * come from the ledger (Measures for credits); the rows from the purchases,
 * and EmployerBillingTest proves they agree. Read-only. It says nothing
 * about what employees did with the credits.
 */
final class EmployerBilling
{
    public const PER_PAGE = 50;

    public function __construct(private Employer $employer) {}

    /**
     * net = credits + fees − back − on its way.
     *
     * @return array{credits: int, fees: int, paid: int, back: int, on_its_way: int, net: int} cents
     */
    public function totals(): array
    {
        $credits = Measures::employer($this->employer)->credits();
        $fees = $this->fees(...E::PURCHASE_FEE_TYPES);
        // Fee money the bank or a refund took back as well; Measures counts only the credits' part.
        $feesBack = -$this->feesOfStripeChanges();
        $paid = $credits[Measures::BOUGHT] + $fees;
        $back = $credits[Measures::REFUNDED] + $feesBack;

        return ['credits' => $credits[Measures::BOUGHT], 'fees' => $fees, 'paid' => $paid, 'back' => $back,
            'on_its_way' => $credits[Measures::REFUND_ON_ITS_WAY], 'net' => $paid - $back - $credits[Measures::REFUND_ON_ITS_WAY]];
    }

    /** Every purchase, newest first. */
    public function purchases(): LengthAwarePaginator
    {
        return $this->employer->creditPurchases()->with(['demoActivity', 'stripeChanges.movements'])->latest('purchased_at')->latest('id')->paginate(self::PER_PAGE);
    }

    /** Refunds of unspent credits HR asked for, whatever became of them. @return Collection<int, Correction> */
    public function refundRequests(): Collection
    {
        return Correction::where('type', Correction::TYPE_EMPLOYER_REFUND)->where('employer_id', $this->employer->id)->latest('id')->get();
    }

    /**
     * One purchase, line by line. back: refunds from the app that went through, and what
     * Stripe took back without the app, less what returned.
     *
     * @return array{lines: list<array{label: string, cents: int}>, total: int, refunds: list<array{label: string, cents: int, at: ?CarbonInterface}>, back: int, net: int, stories: list<array{label: string, tone: string, sentence: string}>}
     */
    public static function of(CreditPurchase $purchase): array
    {
        $lines = [['label' => 'Credits for your '.($purchase->employer?->organizationKind()->people() ?? 'employees'), 'cents' => $purchase->amount_cents]];
        if ($purchase->platform_fee_cents > 0) {
            $lines[] = ['label' => 'Platform fee', 'cents' => (int) $purchase->platform_fee_cents];
        }
        if ($purchase->hasEmployerFee()) {
            $lines[] = ['label' => StripeCheckout::employerFeeLine($purchase), 'cents' => (int) $purchase->employer_fee_cents];
        }
        $refunds = CorrectionAction::where('credit_purchase_id', $purchase->id)->where('status', CorrectionAction::STATUS_SUCCEEDED)->orderBy('id')->get()
            ->map(fn (CorrectionAction $a) => ['label' => $a->kind === CorrectionAction::KIND_SIMULATED ? 'Unspent credits returned (simulated)' : 'Unspent credits refunded to the card', 'cents' => $a->amount_cents, 'at' => $a->completed_at])->all();
        if (($taken = $purchase->takenInStripeCents()) !== 0) {
            $refunds[] = ['label' => 'Returned to the card by a refund or the bank', 'cents' => $taken, 'at' => null];
        }
        $back = array_sum(array_column($refunds, 'cents'));

        return ['lines' => $lines, 'total' => $purchase->totalCents(), 'refunds' => $refunds, 'back' => $back, 'net' => $purchase->totalCents() - $back, 'stories' => PurchaseStory::of($purchase)];
    }

    private function fees(string ...$types): int
    {
        return (int) E::whereIn('type', $types)->whereIn('credit_purchase_id', $this->purchaseIds())->sum('amount_cents');
    }

    private function feesOfStripeChanges(): int
    {
        return (int) DB::table('credit_ledger_entries as e')->join('stripe_movements as m', 'm.id', '=', 'e.stripe_movement_id')
            ->join('stripe_changes as c', 'c.id', '=', 'm.stripe_change_id')->whereIn('c.credit_purchase_id', $this->purchaseIds())
            ->whereIn('e.type', [E::TYPE_STRIPE_FEES_TAKEN, E::TYPE_STRIPE_FEES_RETURNED])->sum('e.amount_cents');
    }

    private function purchaseIds()
    {
        return CreditPurchase::where('employer_id', $this->employer->id)->select('id');
    }
}
