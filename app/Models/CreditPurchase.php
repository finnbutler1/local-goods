<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/**
 * The employer bought credits. A pending purchase is only a request: it has
 * no ledger entry, so its credits can't be handed out or spent. Once paid
 * the amount is a ledger entry on the employer's account: "simulated" (no
 * real money: the seed, or "Pay now" when Stripe keys are missing) or
 * "paid" (Stripe test mode, written only by a verified webhook). See
 * CreditLedger::payPurchase, markPurchasePaidByStripe and ADR 0015.
 */
class CreditPurchase extends Model
{
    public const STATUS_PENDING = 'pending';

    /** Paid with no real money: the seed, and "Pay now" in simulated mode. */
    public const STATUS_SIMULATED = 'simulated';

    /** Paid by card through Stripe Checkout in test mode, confirmed by webhook. */
    public const STATUS_PAID = 'paid';

    /**
     * HR cancelled the payment and Stripe confirmed no payment can still
     * arrive for it (its Checkout was expired or never opened). Never in the
     * ledger, never payable again.
     */
    public const STATUS_CANCELLED = 'cancelled';

    /** Statuses that are in the ledger. */
    public const PAID_STATUSES = [self::STATUS_SIMULATED, self::STATUS_PAID];

    protected $fillable = [
        'employer_id', 'amount_cents', 'platform_fee_cents', 'employer_fee_cents', 'employer_fee_employees', 'employer_fee_unit_cents',
        'employer_fee_month', 'employer_fee_key', 'reference', 'purchased_at', 'status', 'payment_token',
        'stripe_checkout_session_id', 'stripe_payment_intent_id', 'stripe_charge_id', 'paid_at', 'payment_error',
    ];

    protected function casts(): array
    {
        return ['purchased_at' => 'datetime', 'paid_at' => 'datetime'];
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isStripe(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /**
     * What the employer pays: the credits plus the platform fee (0 unless the
     * fee is on, ADR 0021) plus the employer platform fee (0 unless it is on
     * and this is the month's first purchase, ADR 0042).
     */
    public function totalCents(): int
    {
        return $this->amount_cents + (int) $this->platform_fee_cents + (int) $this->employer_fee_cents;
    }

    /** Both fees paid on top of the credits; never credits, never refundable (ADR 0042). */
    public function feeCents(): int
    {
        return (int) $this->platform_fee_cents + (int) $this->employer_fee_cents;
    }

    public function hasEmployerFee(): bool
    {
        return (int) $this->employer_fee_cents > 0;
    }

    /**
     * Cancels a purchase that is still pending; returns how many rows
     * changed (0 or 1). The only way a purchase becomes cancelled. It also
     * frees the month's employer platform fee key, so the employer's next
     * purchase that month carries the fee instead (ADR 0042).
     */
    public static function cancelIfPending(int $id): int
    {
        return self::whereKey($id)->where('status', self::STATUS_PENDING)
            ->update(['status' => self::STATUS_CANCELLED, 'employer_fee_key' => null]);
    }

    /** The demo activity generator's record, if it made this (ADR 0032). Eager-load it on lists. */
    public function demoActivity(): HasOne
    {
        return $this->hasOne(DemoActivityAction::class)->where('status', DemoActivityAction::STATUS_DONE);
    }

    /** Made by the demo activity generator, not by a person (ADR 0032). */
    public function isGeneratedDemoActivity(): bool
    {
        return $this->demoActivity !== null;
    }

    public function employer(): BelongsTo
    {
        return $this->belongsTo(Employer::class);
    }

    /** Stripe-funded payouts this purchase's charge pays for. */
    public function fundedPayouts(): HasMany
    {
        return $this->hasMany(MerchantPayout::class);
    }

    /**
     * Money from this Stripe payment not yet claimed by a merchant transfer
     * or refunded to the employer (ADR 0028). Credits only: the platform fee
     * never funds a transfer. A reversed transfer keeps its claim: a person
     * decides what happens next. With no refunds, exactly as before.
     * A payout claims its whole sale: the transfer plus the Local Goods
     * merchant fee held back from it (ADR 0029), which stays the platform's
     * and so can never fund another transfer or go back to the card.
     * Money refunded in the Stripe Dashboard has left too (ADR 0051), so this
     * can be below zero: a refund after its credits were spent.
     */
    public function unclaimedCents(): int
    {
        return $this->amount_cents - (int) $this->fundedPayouts()->sum(DB::raw('amount_cents + fee_cents')) - $this->refundedCents()
            - min($this->amount_cents, $this->takenInStripeCents());
    }

    /**
     * Credits from this purchase refunded to the employer, or held for a
     * refund on its way (ADR 0028). A refund that was closed without
     * happening no longer counts; one that went through always does.
     */
    public function refundedCents(): int
    {
        return (int) CorrectionAction::where('credit_purchase_id', $this->id)
            ->where(fn ($q) => $q->where('status', CorrectionAction::STATUS_SUCCEEDED)
                ->orWhereHas('correction', fn ($c) => $c->where('status', '!=', Correction::STATUS_CLOSED)))
            ->sum('amount_cents');
    }

    /** Refunds made in the Stripe Dashboard and disputes of this payment (ADR 0051), oldest first. */
    public function stripeChanges(): HasMany
    {
        return $this->hasMany(StripeChange::class)->orderBy('id');
    }

    /** An open or lost dispute: Stripe refuses any refund of the payment, so the app doesn't offer one (ADR 0051). A won one, or an inquiry, doesn't count. */
    public function hasDisputeHoldingMoney(): bool
    {
        return StripeChange::where('credit_purchase_id', $this->id)->where('kind', StripeChange::KIND_DISPUTE)->whereIn('status', StripeChange::DISPUTE_HOLDS_MONEY)->exists();
    }

    /** What Stripe took of this payment for refunds made in its Dashboard and disputes, less what came back (ADR 0051): credits and fees together. */
    public function takenInStripeCents(): int
    {
        return -(int) StripeMovement::whereIn('type', StripeMovement::PAYMENT_TYPES)
            ->whereHas('change', fn ($q) => $q->where('credit_purchase_id', $this->id))->sum('amount_cents');
    }

    /**
     * What may still go back to the employer from this purchase: its credits
     * less what was refunded and, for a Stripe payment, less what merchant
     * transfers already claimed (that money has left Stripe's balance).
     */
    public function refundableCents(): int
    {
        if ($this->hasDisputeHoldingMoney()) {
            return 0;
        }

        return $this->isStripe() ? max(0, $this->unclaimedCents()) : max(0, $this->amount_cents - $this->refundedCents());
    }
}
