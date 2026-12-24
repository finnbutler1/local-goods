<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Money paid, or owed through Stripe, to a merchant for cleared redemptions.
 * Two channels that never mix (ADR 0015):
 *
 * - Simulated: the seed's weekly payouts. Recorded in the ledger with no
 *   Stripe transfer behind them.
 * - Stripe test mode: one row per Stripe-funded cleared redemption, made
 *   when it clears (owed), then pending while the Transfer is sent, then
 *   sent (with its tr_ id and one ledger payout entry) or failed (still
 *   owed, retried later). Only these rows are ever sent to Stripe.
 */
class MerchantPayout extends Model
{
    /** Stripe channel: cleared and funded, waiting for the merchant to finish onboarding. */
    public const STATUS_OWED = 'owed';

    /** Stripe channel: the Transfer is being sent (or we couldn't tell if Stripe got it). */
    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    /** Stripe channel: Stripe refused the Transfer. Still owed; tried again later. */
    public const STATUS_FAILED = 'failed';

    public const STATUS_SIMULATED = 'simulated';

    /**
     * Stripe channel: cleared while payments were blocked, with no Stripe money to pay it from yet (ADR 0051).
     * Owed, never simulated. StripeFunding::fundWaiting makes it owed once a Stripe purchase can pay for it.
     * Its own status, so nothing that sends "owed" rows can send it, older code included.
     */
    public const STATUS_UNFUNDED = 'unfunded';

    /** Stripe channel: sent, then all of it reversed, some or all in the Stripe Dashboard. Never re-sent automatically. A part reversed there leaves it sent, with reversed_at set (ADR 0051). */
    public const STATUS_REVERSED = 'reversed';

    /** Rows that are in the ledger as a payout entry. */
    public const PAID_STATUSES = [self::STATUS_SENT, self::STATUS_SIMULATED];

    /** Every row whose money went out, whether or not some came back since. */
    public const WENT_OUT_STATUSES = [...self::PAID_STATUSES, self::STATUS_REVERSED];

    /** Stripe-channel rows not sent yet: the only ones MerchantPayouts::send may (re)send. */
    public const SENDABLE_STATUSES = [self::STATUS_OWED, self::STATUS_PENDING, self::STATUS_FAILED];

    /** Everything owed through Stripe and not sent, whether or not it may be sent now. */
    public const UNSENT_STATUSES = [...self::SENDABLE_STATUSES, self::STATUS_UNFUNDED];

    public const NO_MONEY_YET = 'There is no Stripe money to pay this from yet. It is sent once there is.';

    protected $fillable = [
        'merchant_id', 'amount_cents', 'status', 'stripe_transfer_id', 'paid_at', 'redemption_id',
        'credit_purchase_id', 'transfer_group', 'source_charge_id', 'idempotency_key', 'attempts', 'failure_reason', 'reversed_at',
        'fee_cents',
    ];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'reversed_at' => 'datetime'];
    }

    public function isStripe(): bool
    {
        return $this->status !== self::STATUS_SIMULATED;
    }

    /** Any of it was reversed in the Stripe Dashboard (ADR 0051). Read from the row itself, so a locked row is up to date. */
    public function wasReversedInStripe(): bool
    {
        return $this->reversed_at !== null || $this->status === self::STATUS_REVERSED;
    }

    /** The merchant is owed these again: one line per reversal made in the Stripe Dashboard. */
    public function reversalLines(): HasMany
    {
        return $this->hasMany(CreditLedgerEntry::class)->where('type', CreditLedgerEntry::TYPE_PAYOUT_REVERSED);
    }

    /** What reversals in the Stripe Dashboard made owed again. */
    public function reversedCents(): int
    {
        return $this->wasReversedInStripe() ? (int) $this->reversalLines()->sum('amount_cents') : 0;
    }

    /** The "Pay again" decision this row pays (ADR 0051), or null for a sale's own payout. */
    public function repayment(): HasOne
    {
        return $this->hasOne(PayoutRepayment::class, 'payout_id');
    }

    /** The "Pay again" decisions made about this payout after a reversal, oldest first. */
    public function paidAgain(): HasMany
    {
        return $this->hasMany(PayoutRepayment::class, 'reversed_payout_id')->orderBy('id');
    }

    /** The sale this money is for: its own, or for a "Pay again" the sale behind the payout it pays again. */
    public function sale(): ?Redemption
    {
        $payout = $this;
        while ($payout !== null && $payout->redemption_id === null) {
            $payout = $payout->repayment?->reversedPayout;
        }

        return $payout?->redemption;
    }

    /** @param  Builder<self>  $query */
    public function scopeStripe(Builder $query): void
    {
        $query->where('status', '!=', self::STATUS_SIMULATED);
    }

    /** @param  Builder<self>  $query */
    public function scopePaid(Builder $query): void
    {
        $query->whereIn('status', self::PAID_STATUSES);
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function redemption(): BelongsTo
    {
        return $this->belongsTo(Redemption::class);
    }

    public function creditPurchase(): BelongsTo
    {
        return $this->belongsTo(CreditPurchase::class);
    }

    /** Corrections a merchant asked for about this payout ("I wasn't paid", ADR 0028). */
    public function corrections(): HasMany
    {
        return $this->hasMany(Correction::class, 'merchant_payout_id')->where('type', Correction::TYPE_MERCHANT_ADJUSTMENT);
    }

    public function latestCorrection(): HasOne
    {
        return $this->hasOne(Correction::class, 'merchant_payout_id')->where('type', Correction::TYPE_MERCHANT_ADJUSTMENT)->latestOfMany();
    }
}
