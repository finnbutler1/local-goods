<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Merchant;
use App\Models\User;
use App\Support\CurrentOrganization;
use Illuminate\Auth\Access\Response;

/**
 * Which shops a login may open on the Shops pages (ADR 0058), like merchant
 * applications: the platform admin any; a BID admin those in their own
 * district, when it has a BID; a judge the demo district's, read-only.
 * Anything else answers 404, as if it didn't exist.
 */
class MerchantPolicy
{
    public function view(User $user, Merchant $merchant): Response
    {
        $judge = $user->isReadOnly() && $merchant->district_id !== null && (int) $merchant->district_id === CurrentOrganization::demoDistrict()?->id;

        return $judge ? Response::allow() : $this->manage($user, $merchant);
    }

    public function manage(User $user, Merchant $merchant): Response
    {
        $allowed = ($user->hasRole(Role::PlatformAdmin) || ($user->hasRole(Role::BidAdmin) && $merchant->district?->bid !== null))
            && app(CurrentOrganization::class)->managesDistrict($user, $merchant->district_id === null ? null : (int) $merchant->district_id);

        return $allowed ? Response::allow() : Response::denyAsNotFound();
    }
}
