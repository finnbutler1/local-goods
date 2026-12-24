<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A refund, dispute or transfer reversal in Stripe that our app did not make
 * (ADR 0051), one row per Stripe object. What it is never changes; how it
 * stands (status, state, which of our records it affects) can. The money is
 * in its movements. Never deleted.
 */
class StripeChange extends Model
{
    public const KIND_REFUND = 'refund';

    public const KIND_DISPUTE = 'dispute';

    public const KIND_TRANSFER_REVERSAL = 'transfer_reversal';

    public const KINDS = [self::KIND_REFUND, self::KIND_DISPUTE, self::KIND_TRANSFER_REVERSAL];

    /** Its purchase, fee or transfer isn't recorded here yet, so nothing is in the ledger. */
    public const STATE_WAITING = 'waiting';

    public const STATE_RECORDED = 'recorded';

    /** A person must look; nothing is in the ledger for it (an inquiry, or something that doesn't add up). */
    public const STATE_FLAGGED = 'flagged';

    public const STATES = [self::STATE_WAITING, self::STATE_RECORDED, self::STATE_FLAGGED];

    /** Which of our records it affects: one at most. */
    public const RECORD_COLUMNS = ['credit_purchase_id', 'bid_program_fee_payment_id', 'merchant_payout_id', 'operating_sweep_id'];

    /** What a change is; everything else may be filled in or updated later. */
    public const FIXED_COLUMNS = ['kind', 'stripe_id'];

    protected $fillable = [
        'kind', 'stripe_id', 'stripe_parent_id', ...self::RECORD_COLUMNS, 'amount_cents', 'currency',
        'status', 'reason', 'state', 'stripe_created_at', 'read_at_ms',
    ];

    protected function casts(): array
    {
        return ['stripe_created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $change) {
            if (! in_array($change->kind, self::KINDS, true) || ! in_array($change->state, self::STATES, true)) {
                throw new LogicException('A Stripe change needs a known kind and state.');
            }
            $records = array_filter(self::RECORD_COLUMNS, fn ($column) => $change->{$column} !== null);
            if (count($records) > 1) {
                throw new LogicException('A Stripe change affects one purchase, fee, payout or sweep, never two.');
            }
            if ($change->state === self::STATE_RECORDED && $records === []) {
                throw new LogicException('A recorded Stripe change must say which record it affects.');
            }
        });
        static::updating(function (self $change) {
            if ($change->isDirty(self::FIXED_COLUMNS)) {
                throw new LogicException('What a Stripe change is never changes.');
            }
            foreach (self::RECORD_COLUMNS as $column) {
                if ($change->isDirty($column) && $change->getOriginal($column) !== null) {
                    throw new LogicException('A Stripe change never moves to another record.');
                }
            }
        });
        static::deleting(fn () => throw new LogicException('Stripe changes are a record and never deleted.'));
    }

    /** Dispute statuses where the bank only asks, or the dispute was headed off: Stripe has taken nothing. */
    public static function isInquiry(string $status): bool
    {
        return str_starts_with($status, 'warning_') || $status === 'prevented';
    }

    /** While it is one of these, Stripe holds the disputed money and refuses a refund of that payment (trial of 2026-12-23). */
    public const DISPUTE_HOLDS_MONEY = ['needs_response', 'under_review', 'lost'];

    public function movements(): HasMany
    {
        return $this->hasMany(StripeMovement::class);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(StripeShortfallSettlement::class);
    }

    public function creditPurchase(): BelongsTo
    {
        return $this->belongsTo(CreditPurchase::class);
    }

    public function bidProgramFeePayment(): BelongsTo
    {
        return $this->belongsTo(BidProgramFeePayment::class);
    }

    public function merchantPayout(): BelongsTo
    {
        return $this->belongsTo(MerchantPayout::class);
    }

    public function operatingSweep(): BelongsTo
    {
        return $this->belongsTo(OperatingSweep::class);
    }
}
