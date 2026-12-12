<?php

namespace App\Services\Memberships;

use App\Enums\Role;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Sandbox\Sandbox;
use App\Support\CurrentOrganization;
use App\Support\DemoLogins;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Removing a membership (ADR 0047 step 5): the only place revoked_at,
 * revoked_by_user_id and revoke_reason are written. The row is never
 * deleted here; memberships:purge deletes it once its keep period is over.
 * The login loses that access on its next request (ResolveMembership), and
 * is signed out if it was its last one.
 *
 * Only the platform admin removes memberships for now. Employer admins
 * removing employees and BID admins removing staff come with invites
 * (ADR 0047 steps 6–7).
 */
class RevokeMembership
{
    public const NOT_ALLOWED = 'Only the platform admin can remove a membership.';

    public const ALREADY_REMOVED = 'That membership was already removed.';

    public const OWN_LAST_PLATFORM = "You can't remove your own last platform admin access: you would lock yourself out.";

    public const SHARED_DEMO_LOGIN = 'The shared demo logins keep their access, so the live demo keeps working.';

    public function revoke(OrganizationMembership $membership, User $by, string $reason): OrganizationMembership
    {
        if (! $by->hasRole(Role::PlatformAdmin)) {
            throw new InvalidArgumentException(self::NOT_ALLOWED);
        }
        if (! Sandbox::active() && DemoLogins::isSharedLogin($membership->user)) {
            throw new InvalidArgumentException(self::SHARED_DEMO_LOGIN);
        }

        return DB::transaction(function () use ($membership, $by, $reason) {
            $row = OrganizationMembership::whereKey($membership->id)->lockForUpdate()->firstOrFail();
            if (! $row->isActive()) {
                throw new InvalidArgumentException(self::ALREADY_REMOVED);
            }

            if ($row->user_id === $by->id && $row->organization_type === OrganizationMembership::TYPE_PLATFORM) {
                $platformLeft = OrganizationMembership::where('user_id', $by->id)->active()
                    ->where('organization_type', OrganizationMembership::TYPE_PLATFORM)->lockForUpdate()->count();
                if ($platformLeft <= 1) {
                    throw new InvalidArgumentException(self::OWN_LAST_PLATFORM);
                }
            }

            $row->forceFill(['revoked_at' => now(), 'revoked_by_user_id' => $by->id, 'revoke_reason' => trim($reason)])->save();
            app(CurrentOrganization::class)->forget();

            return $row;
        });
    }
}
