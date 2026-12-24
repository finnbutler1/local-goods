<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One time Stripe moved money for a StripeChange (ADR 0051): negative left
 * our Stripe balance, positive came back. Append-only. Stripe's own id for
 * the movement is required and unique, so each is saved, and booked, once.
 */
class StripeMovement extends Model
{
    public const TYPE_REFUND = 'refund';

    public const TYPE_REFUND_FAILED = 'refund_failed';

    public const TYPE_DISPUTE = 'dispute';

    public const TYPE_DISPUTE_RETURNED = 'dispute_returned';

    public const TYPE_TRANSFER_REVERSAL = 'transfer_reversal';

    /** Money from a card payment leaving our Stripe balance, or coming back to it. */
    public const PAYMENT_TYPES = [self::TYPE_REFUND, self::TYPE_REFUND_FAILED, self::TYPE_DISPUTE, self::TYPE_DISPUTE_RETURNED];

    /** Every type and the sign of its amount. */
    public const SIGN_OF_TYPE = [
        self::TYPE_REFUND => -1,
        self::TYPE_REFUND_FAILED => 1,
        self::TYPE_DISPUTE => -1,
        self::TYPE_DISPUTE_RETURNED => 1,
        self::TYPE_TRANSFER_REVERSAL => 1,
    ];

    public const VIA_WEBHOOK = 'webhook';

    /** It was waiting for its purchase to be paid. */
    public const VIA_PAYMENT = 'payment';

    public const VIA_ADMIN = 'admin';

    public const VIA = [self::VIA_WEBHOOK, self::VIA_PAYMENT, self::VIA_ADMIN];

    public const UPDATED_AT = null;

    protected $fillable = [
        'stripe_change_id', 'balance_transaction_id', 'type', 'amount_cents', 'fee_cents', 'occurred_at', 'recorded_via', 'recorded_by_user_id',
    ];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $movement) {
            $sign = self::SIGN_OF_TYPE[$movement->type] ?? throw new LogicException('Unknown Stripe movement type.');

            if (trim((string) $movement->balance_transaction_id) === '') {
                throw new LogicException('A Stripe movement needs Stripe\'s own id for it.');
            }
            if ($movement->amount_cents * $sign <= 0) {
                throw new LogicException('A '.$movement->type.' movement has the wrong sign, or no amount.');
            }
            if (! in_array($movement->recorded_via, self::VIA, true) || ($movement->recorded_via === self::VIA_ADMIN) !== ($movement->recorded_by_user_id !== null)) {
                throw new LogicException('A Stripe movement says how it was recorded, and by whom only when a person did it.');
            }
        });
        static::updating(fn () => throw new LogicException('Stripe movements are append-only.'));
        static::deleting(fn () => throw new LogicException('Stripe movements are append-only.'));
    }

    public function change(): BelongsTo
    {
        return $this->belongsTo(StripeChange::class, 'stripe_change_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(CreditLedgerEntry::class);
    }
}
