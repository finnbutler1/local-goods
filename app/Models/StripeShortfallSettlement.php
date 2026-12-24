<?php

namespace App\Models;

use App\Enums\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A platform admin's decision on a shortfall a Stripe refund or dispute left
 * (ADR 0051): collect it from the employer's unspent credits, or cover it
 * from fees Local Goods has earned. Always a reason. Append-only. No money
 * moves in Stripe for one.
 */
class StripeShortfallSettlement extends Model
{
    public const COLLECT = 'collect';

    public const COVER = 'cover';

    public const METHODS = [self::COLLECT, self::COVER];

    public const UPDATED_AT = null;

    protected $fillable = ['stripe_change_id', 'method', 'amount_cents', 'reviewed_against_cents', 'reason', 'decided_by_user_id', 'request_key'];

    protected static function booted(): void
    {
        static::creating(function (self $settlement) {
            if (! in_array($settlement->method, self::METHODS, true) || trim((string) $settlement->reason) === '') {
                throw new LogicException('A shortfall settlement needs collect or cover, and a reason.');
            }
            if ($settlement->amount_cents <= 0 || $settlement->amount_cents > $settlement->reviewed_against_cents) {
                throw new LogicException('A shortfall settlement is more than zero and never more than the shortfall reviewed.');
            }
            if (! User::find($settlement->decided_by_user_id)?->hasRole(Role::PlatformAdmin)) {
                throw new LogicException('Only a platform admin settles a shortfall.');
            }
        });
        static::updating(fn () => throw new LogicException('Shortfall settlements are append-only.'));
        static::deleting(fn () => throw new LogicException('Shortfall settlements are append-only.'));
    }

    public function change(): BelongsTo
    {
        return $this->belongsTo(StripeChange::class, 'stripe_change_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(CreditLedgerEntry::class);
    }
}
