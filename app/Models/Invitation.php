<?php

namespace App\Models;

use App\Enums\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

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

    protected $hidden = ['token_hash', 'email_proof_hash'];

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

    /** The model class behind each organization_type an invite can be for. */
    public const MODEL_OF_TYPE = [
        OrganizationMembership::TYPE_EMPLOYER => Employer::class,
        OrganizationMembership::TYPE_MERCHANT => Merchant::class,
        OrganizationMembership::TYPE_DISTRICT => District::class,
    ];

    /** The organization_type for an employer, merchant or district. */
    public static function typeOf(Model $organization): string
    {
        return array_search($organization::class, self::MODEL_OF_TYPE, true)
            ?: throw new InvalidArgumentException('An invite is for an employer, a merchant or a district.');
    }

    /**
     * Only for an employer invite (organization_type employer): the id would
     * name some other employer for a merchant or district invite. Anything
     * that names the organization uses organization() or organizationName().
     */
    public function employer(): BelongsTo
    {
        return $this->belongsTo(Employer::class, 'organization_id');
    }

    /** The employer, merchant or district this invite is for, or null if it no longer exists. */
    public function organization(): ?Model
    {
        $class = self::MODEL_OF_TYPE[$this->organization_type] ?? null;

        return $class === null ? null : $class::find($this->organization_id);
    }

    /** "Meridian Policy Group", "Farragut Grind", "Golden Triangle BID". */
    public function organizationName(): string
    {
        return $this->organization()?->name ?? 'An organization that no longer exists';
    }

    /** What the invite makes someone: "Employee", or "Resident" in a residential building (ADR 0062). */
    public function roleLabel(): string
    {
        $organization = $this->organization();

        return $organization instanceof Employer ? $organization->organizationKind()->roleLabel($this->role) : $this->role->label();
    }

    /** An invite from a residential building (ADR 0062). */
    public function isForBuilding(): bool
    {
        $organization = $this->organization();

        return $organization instanceof Employer && $organization->isBuilding();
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
