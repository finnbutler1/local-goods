<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Redemption;
use App\Models\User;
use App\Support\CurrentOrganization;
use Illuminate\Auth\Access\Response;

class RedemptionPolicy
{
    /**
     * Approve or reject a redemption held by Redemption Fraud Detection.
     * The platform admin decides any; a BID admin only payments at merchants
     * in their own district (ADR 0047 step 2): another district's payment
     * answers 404, as if it didn't exist. Judges can look but never decide.
     */
    public function review(User $user, Redemption $redemption): Response
    {
        if (! $user->hasRole(Role::BidAdmin, Role::PlatformAdmin) || $user->isReadOnly()) {
            return Response::deny();
        }

        $districtId = $redemption->merchant()->value('district_id');

        return app(CurrentOrganization::class)->managesDistrict($user, $districtId === null ? null : (int) $districtId)
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
