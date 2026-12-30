<?php

namespace App\Models;

use App\Services\Auth\SignInEmailChanges;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Adding a personal email, or moving a sign-in to a new address (ADR 0061).
 * Only SignInEmailChanges writes one. At most one is open per login
 * (open_user_id is unique). Deleted 30 days after it ends.
 */
#[Hidden(['token_hash', 'new_email'])]
class SignInEmailChange extends Model
{
    /** Links go to this address from now on; signing in stays as it is. */
    public const PERSONAL = 'personal';

    /** The person signs in with this address from now on. */
    public const MOVE = 'move';

    /** The same, by Local Goods, for someone who can't sign in: HR's word, their proof, two notices and a wait. */
    public const BY_LOCAL_GOODS = 'local_goods';

    protected $guarded = [];

    protected function casts(): array
    {
        return array_fill_keys(['expires_at', 'hr_confirmed_at', 'proved_at', 'notified_at', 'waits_until', 'completed_at', 'cancelled_at'], 'datetime') + ['failed_proofs' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeByLocalGoods(Builder $query): void
    {
        $query->where('kind', self::BY_LOCAL_GOODS);
    }

    /** Not finished, not stopped and not out of time. */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('completed_at')->whereNull('cancelled_at')->where('created_at', '>', now()->subDays(SignInEmailChanges::MAX_DAYS))
            ->where(fn (Builder $q) => $q->where('expires_at', '>', now())->orWhereNotNull('proved_at'));
    }

    public function isOpen(): bool
    {
        return $this->completed_at === null && $this->cancelled_at === null && $this->created_at->gt(now()->subDays(SignInEmailChanges::MAX_DAYS))
            && ($this->expires_at?->isFuture() || $this->proved_at !== null);
    }

    public function isByLocalGoods(): bool
    {
        return $this->kind === self::BY_LOCAL_GOODS;
    }

    /** Everything is in and the wait is over: a platform admin may finish it. */
    public function isReady(): bool
    {
        return $this->isByLocalGoods() && $this->isOpen() && $this->hr_confirmed_at !== null && $this->proved_at !== null
            && $this->notified_at !== null && $this->waits_until !== null && $this->waits_until->isPast();
    }
}
