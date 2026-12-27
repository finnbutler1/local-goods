<?php

namespace App\Models;

use App\Enums\AuditAction;
use App\Enums\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One line of the admin audit log (ADR 0056): who did what, and when. Only
 * App\Services\Audit\AuditLog adds one, and no line is ever edited. The one
 * delete is audit-log:purge, for old sign-ins and downloads only.
 */
class AdminAuditEvent extends Model
{
    public const PERSON = 'person';

    public const COMMAND = 'command';

    public const DEPLOY = 'deploy';

    /** Someone not signed in: a failed try, or an applicant using their own status link. */
    public const VISITOR = 'visitor';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['occurred_at' => 'immutable_datetime', 'action' => AuditAction::class, 'actor_role' => Role::class, 'details' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The audit log is never edited.'));
        static::deleting(fn () => throw new LogicException('The audit log is never deleted line by line.'));
    }

    /** Null once the account is gone; its number stays on the line. */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /** @param  Builder<self>  $query */
    public function scopeShortLived(Builder $query): void
    {
        $query->whereIn('action', array_values(array_filter(AuditAction::cases(), fn (AuditAction $a) => $a->isShortLived())));
    }
}
