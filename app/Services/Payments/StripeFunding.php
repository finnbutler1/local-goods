<?php

namespace App\Services\Payments;

use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Models\MerchantPayout;
use App\Models\Redemption;
use App\Support\StripeMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Decides, when a redemption clears, whether it will be paid through Stripe
 * (ADR 0015). Only if Stripe test mode is on, the TransferGate allows it,
 * and a Stripe-paid purchase still has enough unclaimed money to fund it.
 * The employer's credits are one pool, so purchases are matched oldest
 * first; this way Stripe transfers can never add up to more than Stripe
 * actually received. Anything else (seeded history, simulated purchases,
 * simulated mode) stays simulated and is never sent to Stripe.
 *
 * While payments are blocked (StripeMode::blocked, ADR 0051) nothing is
 * simulated: a sale the Stripe money can't cover gets an unfunded row, which
 * is owed but never sent. fundWaiting() matches those, oldest first, once a
 * Stripe purchase can pay for them.
 *
 * The row is for the sale less the Local Goods merchant fee snapshotted on
 * it (ADR 0029): that is what is transferred, and the fee stays in the
 * platform's balance. The purchase is matched on the whole sale, the
 * credits actually spent. A sale whose fee is all of it has nothing to
 * transfer, so it gets no row.
 *
 * Call inside the transaction that clears the redemption, which must have
 * called lockPurchases first: on MySQL a transaction's snapshot starts at its
 * first plain SELECT, so a lock taken after one leaves unclaimedCents reading
 * from before a claim that committed while we waited, and the same money is
 * claimed twice. Lock order everywhere: employer, employee, purchases, then
 * everything else, so these locks always queue in the same direction. The
 * employer comes first because locking the purchases also locks the gap for a
 * new one, and a new purchase (CreditLedger::requestPurchase) takes the
 * employer's lock first, so the two can never overlap.
 */
class StripeFunding
{
    public function __construct(private TransferGate $gate) {}

    /** The first lock of a transaction that may claim(). Nothing to lock when simulated. */
    public function lockEmployer(int $employerId): void
    {
        if (! StripeMode::simulated()) {
            Employer::whereKey($employerId)->lockForUpdate()->first();
        }
    }

    /** Locks the purchases claim() chooses from: after the employee's lock, before the transaction's first plain SELECT. Nothing to lock when simulated. */
    public function lockPurchases(int $employerId): void
    {
        if (! StripeMode::simulated()) {
            $this->fundingPurchases($employerId)->lockForUpdate()->get();
        }
    }

    public function claim(Redemption $redemption): ?MerchantPayout
    {
        if (StripeMode::simulated() || ! $this->gate->allows($redemption)) {
            return null;
        }

        if (MerchantPayout::where('redemption_id', $redemption->id)->exists()) {
            return null;
        }

        $purchase = $this->purchaseFor($redemption->employee->employer_id, $redemption->amount_cents);

        // No Stripe money for it: paid for with the employer's simulated credits, so its payout is simulated.
        if ($purchase === null && StripeMode::active()) {
            return null;
        }

        $fee = (int) $redemption->merchant_fee_cents;

        if ($redemption->amount_cents - $fee <= 0) {
            return null;
        }

        if ($purchase === null) {
            return MerchantPayout::create([
                'merchant_id' => $redemption->merchant_id,
                'amount_cents' => $redemption->amount_cents - $fee,
                'fee_cents' => $fee,
                'status' => MerchantPayout::STATUS_UNFUNDED,
                'redemption_id' => $redemption->id,
                'failure_reason' => MerchantPayout::NO_MONEY_YET,
            ]);
        }

        return MerchantPayout::create([
            'merchant_id' => $redemption->merchant_id,
            'amount_cents' => $redemption->amount_cents - $fee,
            'fee_cents' => $fee,
            'status' => MerchantPayout::STATUS_OWED,
            'redemption_id' => $redemption->id,
            'credit_purchase_id' => $purchase->id,
            'transfer_group' => $purchase->reference,
            'source_charge_id' => $purchase->stripe_charge_id,
        ]);
    }

    /**
     * Matches sales cleared while payments were blocked to Stripe money that
     * can pay for them now, oldest first; one that is too big for what is
     * left waits without holding up a smaller one. Only makes them owed:
     * MerchantPayouts sends them, asking the fraud gate and the solvency
     * check again. Its own transaction, never inside another: every lock is
     * taken before the first plain read, so the same money is never matched
     * twice.
     *
     * @return list<int> the merchants with something to send now
     */
    public function fundWaiting(int $employerId): array
    {
        if (! StripeMode::active()) {
            return [];
        }

        return DB::transaction(function () use ($employerId) {
            $this->lockEmployer($employerId);
            $this->lockPurchases($employerId);

            $merchants = [];
            foreach (self::waiting($employerId)->pluck('id') as $id) {
                $row = MerchantPayout::whereKey($id)->lockForUpdate()->first();
                if ($row?->status !== MerchantPayout::STATUS_UNFUNDED || ! $this->gate->allows($row->redemption)
                    || ($purchase = $this->purchaseFor($employerId, $row->amount_cents + $row->fee_cents)) === null) {
                    continue;
                }

                $row->update(['status' => MerchantPayout::STATUS_OWED, 'credit_purchase_id' => $purchase->id, 'transfer_group' => $purchase->reference,
                    'source_charge_id' => $purchase->stripe_charge_id, 'failure_reason' => null]);
                $merchants[$row->merchant_id] = $row->merchant_id;
            }

            return array_values($merchants);
        });
    }

    /** Every employer with a sale waiting for Stripe money. @return list<int> */
    public static function employersWaiting(): array
    {
        return self::waiting()->with('redemption.employee')->get()->map(fn (MerchantPayout $p) => $p->redemption->employee->employer_id)->unique()->sort()->values()->all();
    }

    /** Sales cleared while payments were blocked and not matched to Stripe money yet, oldest first. */
    public static function waiting(?int $employerId = null): Builder
    {
        return MerchantPayout::where('status', MerchantPayout::STATUS_UNFUNDED)
            ->when($employerId !== null, fn ($q) => $q->whereHas('redemption.employee', fn ($e) => $e->where('employer_id', $employerId)))
            ->orderBy('id');
    }

    /**
     * The oldest Stripe purchase with enough unclaimed money for a sale. The
     * second limit only ever applies to an employer that also has simulated
     * credits, after Stripe took money back (StripeCredits).
     */
    private function purchaseFor(int $employerId, int $cents): ?CreditPurchase
    {
        $purchase = $this->fundingPurchases($employerId)->lockForUpdate()->get()
            ->first(fn (CreditPurchase $p) => $p->unclaimedCents() >= $cents);

        return $purchase === null || StripeCredits::leftCents($employerId) < $cents ? null : $purchase;
    }

    /** The employer's Stripe-paid purchases, oldest first. */
    private function fundingPurchases(int $employerId): Builder
    {
        return CreditPurchase::where('employer_id', $employerId)
            ->where('status', CreditPurchase::STATUS_PAID)
            ->whereNotNull('stripe_charge_id')
            ->orderBy('paid_at')->orderBy('id');
    }
}
