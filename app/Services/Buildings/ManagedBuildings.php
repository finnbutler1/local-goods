<?php

namespace App\Services\Buildings;

use App\Enums\Role;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Support\CurrentOrganization;
use Illuminate\Support\Collection;

/** The residential buildings one person runs: those they are an active manager of, and no others (ADR 0062). */
final class ManagedBuildings
{
    /** @return Collection<int, OrganizationMembership> by building name */
    public static function memberships(User $user): Collection
    {
        return app(CurrentOrganization::class)->active($user)
            ->filter(fn (OrganizationMembership $m) => $m->role === Role::EmployerAdmin && $m->employer()?->isBuilding())
            ->sortBy(fn (OrganizationMembership $m) => $m->organizationName())->values();
    }

    /** @return Collection<int, Employer> */
    public static function of(User $user): Collection
    {
        return self::memberships($user)->map(fn (OrganizationMembership $m) => $m->employer());
    }
}
