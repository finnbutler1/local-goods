<?php

namespace App\Models;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Services\Audit\AuditLog;
use App\Support\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Which organization a login belongs to, and as what (ADR 0047 §1): the
 * platform, a district (BID admin), an employer (HR admin or employee) or a
 * merchant. A login may have several. Revoked rows are kept (revoked_at),
 * never deleted by the app; they are kept while the account exists.
 *
 * employees.user_id and merchants.user_id stay: the wallet and the
 * merchant record still follow those links. users.role is retired
 * (ADR 0047 step 11). A membership says what a
 * login may manage. CurrentOrganization picks one per request.
 */
class OrganizationMembership extends Model
{
    public const TYPE_PLATFORM = 'platform';

    public const TYPE_DISTRICT = 'district';

    public const TYPE_EMPLOYER = 'employer';

    public const TYPE_MERCHANT = 'merchant';

    public const TYPES = [self::TYPE_PLATFORM, self::TYPE_DISTRICT, self::TYPE_EMPLOYER, self::TYPE_MERCHANT];

    /** The organization type each role belongs to. Judges have none. */
    public const TYPE_OF_ROLE = [
        'platform_admin' => self::TYPE_PLATFORM,
        'bid_admin' => self::TYPE_DISTRICT,
        'employer_admin' => self::TYPE_EMPLOYER,
        'employee' => self::TYPE_EMPLOYER,
        'merchant' => self::TYPE_MERCHANT,
    ];

    protected $fillable = ['user_id', 'organization_type', 'organization_id', 'role', 'created_by_user_id', 'invitation_id'];

    protected function casts(): array
    {
        return ['role' => Role::class, 'revoked_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $m) {
            $role = $m->role instanceof Role ? $m->role->value : (string) $m->role;
            if ((self::TYPE_OF_ROLE[$role] ?? null) !== $m->organization_type) {
                throw new LogicException("A {$role} membership can't belong to a {$m->organization_type}.");
            }
            if (($m->organization_type === self::TYPE_PLATFORM) !== ($m->organization_id === null)) {
                throw new LogicException('Only a platform membership has no organization.');
            }
            // The unique index can't see a null organization id, so platform rows are checked here.
            if (self::matching($m->user_id, $m->organization_type, $m->organization_id, $role)->exists()) {
                throw new LogicException('That membership already exists.');
            }
        });
        static::deleting(fn () => throw new LogicException('Memberships are revoked, never deleted.'));
        // CurrentOrganization keeps each login's rows for the request: a change counts at once.
        static::saved(fn () => app(CurrentOrganization::class)->forget());
        // A new platform admin, however it was made, or one given back their access (ADR 0056).
        static::saved(function (self $m) {
            if ($m->role === Role::PlatformAdmin && $m->isActive() && ($m->wasRecentlyCreated || $m->wasChanged('revoked_at'))) {
                AuditLog::record(AuditAction::PlatformAdminAdded, AuditLog::whoeverIsHere(), $m->user);
            }
        });
    }

    /** A platform admin's access and its line in the audit log are saved together, whoever calls this. */
    public function save(array $options = []): bool
    {
        return $this->organization_type === self::TYPE_PLATFORM ? DB::transaction(fn () => parent::save($options)) : parent::save($options);
    }

    /**
     * The membership, made if it isn't there yet (seeders, the sandbox, a
     * merchant going live). Never revives a revoked one.
     */
    public static function ensure(User $user, Role $role, ?Model $organization, ?User $by = null): self
    {
        $type = self::TYPE_OF_ROLE[$role->value] ?? throw new LogicException("A {$role->value} has no organization.");
        $id = $organization?->getKey();

        return self::matching($user->id, $type, $id, $role->value)->first()
            ?? self::create(['user_id' => $user->id, 'organization_type' => $type, 'organization_id' => $id,
                'role' => $role, 'created_by_user_id' => $by?->id]);
    }

    public static function matching(int $user, string $type, ?int $organization, string $role): Builder
    {
        return self::query()->where('user_id', $user)->where('organization_type', $type)->where('role', $role)
            ->where(fn ($q) => $organization === null ? $q->whereNull('organization_id') : $q->where('organization_id', $organization));
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function employer(): ?Employer
    {
        return $this->organization_type === self::TYPE_EMPLOYER ? Employer::find($this->organization_id) : null;
    }

    public function district(): ?District
    {
        return $this->organization_type === self::TYPE_DISTRICT ? District::find($this->organization_id) : null;
    }

    public function merchant(): ?Merchant
    {
        return $this->organization_type === self::TYPE_MERCHANT ? Merchant::find($this->organization_id) : null;
    }

    /** "Employer admin", or "Building manager" in a residential building (ADR 0062). */
    public function roleLabel(): string
    {
        return $this->employer()?->organizationKind()->roleLabel($this->role) ?? $this->role->label();
    }

    /** Where this membership lands after logging in or switching. */
    public function homeRoute(): string
    {
        return $this->role === Role::EmployerAdmin && ($employer = $this->employer()) !== null ? $employer->organizationKind()->homeRoute() : $this->role->dashboardRoute();
    }

    /** "Meridian Policy Group", "Golden Triangle", "Local Goods" (the platform). */
    public function organizationName(): string
    {
        return match ($this->organization_type) {
            self::TYPE_PLATFORM => 'Local Goods',
            self::TYPE_DISTRICT => $this->district()?->name,
            self::TYPE_EMPLOYER => $this->employer()?->name,
            self::TYPE_MERCHANT => $this->merchant()?->name,
            default => null,
        } ?? 'An organization that no longer exists';
    }
}
