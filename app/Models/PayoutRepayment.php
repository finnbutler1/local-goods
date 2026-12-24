<?php

namespace App\Models;

use App\Enums\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * "Pay again" (ADR 0051): a platform admin's decision to pay a merchant again
 * what was reversed in the Stripe Dashboard, always with a reason. The money
 * is a normal payout row of its own. Only PayAgain makes one. The decision
 * never changes or goes; only sent_at is filled in, once, when Stripe has made
 * the transfer. Until then it is open, and the database allows one open
 * decision per reversed payout (open_payout_id, which it works out itself).
 */
class PayoutRepayment extends Model
{
    protected $fillable = ['reversed_payout_id', 'payout_id', 'reason', 'decided_by_user_id', 'request_key'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $repayment) {
            if (trim((string) $repayment->reason) === '' || ! User::find($repayment->decided_by_user_id)?->hasRole(Role::PlatformAdmin)) {
                throw new LogicException('Only a platform admin pays a merchant again, and always with a reason.');
            }
            if ($repayment->payout_id === $repayment->reversed_payout_id) {
                throw new LogicException('A payout can\'t pay itself again.');
            }
        });
        static::updating(fn () => throw new LogicException('Pay again decisions are append-only.'));
        static::deleting(fn () => throw new LogicException('Pay again decisions are append-only.'));
    }

    /** Stripe made the transfer for this payout, however we heard. Once; not a repayment or already marked: nothing. */
    public static function markSent(MerchantPayout $payout): void
    {
        self::where('payout_id', $payout->id)->whereNull('sent_at')->update(['sent_at' => $payout->paid_at ?? now()]);
    }

    public function isOpen(): bool
    {
        return $this->sent_at === null;
    }

    public function reversedPayout(): BelongsTo
    {
        return $this->belongsTo(MerchantPayout::class, 'reversed_payout_id');
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(MerchantPayout::class, 'payout_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }
}
