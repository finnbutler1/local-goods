<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\MerchantApplication;
use App\Models\User;
use App\Support\CurrentOrganization;
use Illuminate\Auth\Access\Response;

/**
 * Which merchant applications a login may open and act on (ADR 0047 step
 * 2): the platform admin any; a BID admin those to join their own
 * district; a judge the demo district's, read-only. Another district's
 * application answers 404, as if it didn't exist. Who may decide at all
 * stays the decide-merchant-applications gate.
 */
class MerchantApplicationPolicy
{
    public function view(User $user, MerchantApplication $application): Response
    {
        $current = app(CurrentOrganization::class);
        $districtId = $application->district_id === null ? null : (int) $application->district_id;

        $allowed = match (true) {
            $user->isReadOnly() => $districtId !== null && $districtId === CurrentOrganization::demoDistrict()?->id,
            $user->hasRole(Role::BidAdmin, Role::PlatformAdmin) => $current->managesDistrict($user, $districtId),
            default => false,
        };

        return $allowed ? Response::allow() : Response::denyAsNotFound();
    }
}
