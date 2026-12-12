<?php

namespace App\Models;

use App\Enums\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An invite link (ADR 0047 §4, step 6): for one email, one role, one
 * organization (an employer in this step) and, for an employee, one roster
 * row. Only App\Services\Invitations\Invitations changes these rows. The
 * token is never stored, only its SHA-256, cleared once the invite is used
 * or revoked.
 */
class Invitation extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'role' => Role::class,
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
            'previous_revoked_at' => 'datetime',
        ];
    }

    /** Not used, not revoked, not expired. */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public function isOpen(): bool
    {
        return $this->accepted_at === null && $this->revoked_at === null && $this->expires_at->isFuture();
    }

    public function employer(): BelongsTo
    {
        return $this->belongsTo(Employer::class, 'organization_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }

    public function previousRevokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'previous_revoked_by_user_id');
    }
}
