<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\EmployerApplication;
use App\Models\User;
use App\Services\Employers\EmployerApplications;
use App\Support\CurrentOrganization;
use Illuminate\Auth\Access\Response;

/**
 * Which employer applications a login may open and act on (ADR 0047 step
 * 8): the platform admin any; a BID admin those to join their own
 * district, and only when that district has a BID row (decision 15: no
 * BID partner = platform admin only); a judge the demo district's,
 * read-only. Anything else answers 404, as if it didn't exist.
 */
class EmployerApplicationPolicy
{
    public function view(User $user, EmployerApplication $application): Response
    {
        $allowed = match (true) {
            $user->isReadOnly() => (int) $application->district_id === CurrentOrganization::demoDistrict()?->id,
            $user->hasRole(Role::PlatformAdmin) => true,
            $user->hasRole(Role::BidAdmin) => EmployerApplications::mayDecide($user, $application),
            default => false,
        };

        return $allowed ? Response::allow() : Response::denyAsNotFound();
    }
}
