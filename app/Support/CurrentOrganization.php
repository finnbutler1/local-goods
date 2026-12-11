<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Which organization the signed-in login is acting for on this request
 * (ADR 0047 §2). Controllers take "my employer" from here, never from "the
 * first row". ResolveMembership re-reads the memberships on every request,
 * so a revoked one stops counting at once.
 *
 * - With one active membership of a role, that one.
 * - With several, the one chosen in the session (SESSION_KEY; the
 *   /choose page that sets it is ADR 0047 step 5), otherwise the lowest id.
 * - Judges (read-only) have no membership. They "view as" the demo
 *   organizations: the employer named in demo.accounts.employer_admin.business.
 */
class CurrentOrganization
{
    public const SESSION_KEY = 'membership_id';

    /** @var array<int, Collection<int, OrganizationMembership>> user id => every membership row, revoked ones included */
    private array $loaded = [];

    public function forget(): void
    {
        $this->loaded = [];
    }

    /** @return Collection<int, OrganizationMembership> every row of the user's, revoked ones included, by id */
    public function memberships(?User $user = null): Collection
    {
        $user ??= auth()->user();
        if ($user === null) {
            return collect();
        }

        return $this->loaded[$user->id] ??= OrganizationMembership::where('user_id', $user->id)->orderBy('id')->get();
    }

    /** The user's active membership for $role this request, or null. */
    public function forRole(Role $role, ?User $user = null): ?OrganizationMembership
    {
        $active = $this->memberships($user)->filter(fn (OrganizationMembership $m) => $m->isActive() && $m->role === $role)->values();
        $chosen = request()->hasSession() ? request()->session()->get(self::SESSION_KEY) : null;

        return $active->firstWhere('id', $chosen) ?? $active->first();
    }

    /**
     * The employer the signed-in HR admin manages: their active employer
     * membership. A judge views the demo employer, read-only. Anyone else: null.
     */
    public function employer(?User $user = null): ?Employer
    {
        $user ??= auth()->user();
        if ($user === null) {
            return null;
        }

        if ($user->isReadOnly()) {
            return self::demoEmployer();
        }

        return $this->forRole(Role::EmployerAdmin, $user)?->employer();
    }

    /** True if $user has an active membership as HR admin of $employer. */
    public function managesEmployer(User $user, Employer $employer): bool
    {
        return OrganizationMembership::matching($user->id, OrganizationMembership::TYPE_EMPLOYER, $employer->id, Role::EmployerAdmin->value)
            ->active()->exists();
    }

    /** What judges "view as": the demo employer (ADR 0047 §2.2; is_demo replaces the name in step 3). */
    public static function demoEmployer(): ?Employer
    {
        return Employer::where('name', config('demo.accounts.employer_admin.business'))->orderBy('id')->first();
    }
}
