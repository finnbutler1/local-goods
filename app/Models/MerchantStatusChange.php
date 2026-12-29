<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** One thing a person decided about a shop after its application, with the reason (ADR 0058). Append-only. */
class MerchantStatusChange extends Model
{
    public const UPDATED_AT = null;

    public const WAITING = 'waiting_for_check';

    public const PROBLEM = 'check_problem';

    public const CONFIRMED = 'confirmed';

    /** What ShopConfirmations writes; the rest comes from ShopStatus. */
    public const CHECKS = [self::WAITING, self::PROBLEM, self::CONFIRMED];

    public const SUSPENDED = 'suspended';

    public const REOPENED = 'reopened';

    public const PAYOUTS_PAUSED = 'payouts_paused';

    public const PAYOUTS_RESUMED = 'payouts_resumed';

    public const CLOSED = 'closed';

    public const LABELS = [self::WAITING => 'Waiting for a check', self::PROBLEM => 'Something doesn\'t fit', self::CONFIRMED => 'Confirmed',
        self::SUSPENDED => 'Suspended', self::REOPENED => 'Opened again', self::PAYOUTS_PAUSED => 'Payouts paused', self::PAYOUTS_RESUMED => 'Payouts started again',
        self::CLOSED => 'Closed'];

    protected $fillable = ['merchant_id', 'action', 'reason', 'changed_by_user_id', 'created_at'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A decision about a shop is never edited.'));
        static::deleting(fn () => throw new LogicException('A decision about a shop is never deleted.'));
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }

    public function label(): string
    {
        return self::LABELS[$this->action] ?? $this->action;
    }

    /** By initials; "Local Goods" when the app did it itself. */
    public function who(): string
    {
        return $this->changedBy === null ? 'Local Goods' : User::initialsOf($this->changedBy->name);
    }
}
