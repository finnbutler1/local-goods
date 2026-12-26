<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One change to the automatic payment limits (ADR 0053): who, when, old →
 * new and why. Append-only: the newest row is the current limit, so the
 * history is never rewritten. Only PaymentLimitSettings::change writes one;
 * the first came with the migration and has no person on it.
 */
class PaymentLimitChange extends Model
{
    protected $fillable = ['payment_cents', 'daily_cents', 'previous_payment_cents', 'previous_daily_cents', 'reason', 'changed_by_user_id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Payment limit changes are an audit log and never edited.'));
        static::deleting(fn () => throw new LogicException('Payment limit changes are an audit log and never deleted.'));
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }
}
