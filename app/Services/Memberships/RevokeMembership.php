<?php

namespace App\Services\Memberships;

use App\Enums\Role;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations\Invitations;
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
 * Who may remove: the platform admin (any membership), and an employer
 * admin (ADR 0047 step 6) for employee and HR admin memberships of the
 * employer they are acting for now. An employer is never left without an
 * HR admin by one removing themselves. BID admins removing staff come in
 * step 7. Removing an HR admin also revokes the invites they made there.
 */
class RevokeMembership
{
    public const NOT_ALLOWED = "You can't remove this access.";

    public const OWN_LAST_EMPLOYER_ADMIN = "You're this employer's only HR admin, so you can't remove your own access. Invite another HR admin first.";

    public const ALREADY_REMOVED = 'That membership was already removed.';

    public const OWN_LAST_PLATFORM = "You can't remove your own last platform admin access: you would lock yourself out.";

    public const SHARED_DEMO_LOGIN = 'The shared demo logins keep their access, so the live demo keeps working.';

    public function revoke(OrganizationMembership $membership, User $by, string $reason): OrganizationMembership
    {
        if (! self::mayRemove($membership, $by)) {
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

            if ($row->user_id === $by->id && $row->role === Role::EmployerAdmin) {
                $adminsLeft = OrganizationMembership::where('organization_type', OrganizationMembership::TYPE_EMPLOYER)
                    ->where('organization_id', $row->organization_id)->where('role', Role::EmployerAdmin->value)
                    ->active()->lockForUpdate()->count();
                if ($adminsLeft <= 1) {
                    throw new InvalidArgumentException(self::OWN_LAST_EMPLOYER_ADMIN);
                }
            }

            $row->forceFill(['revoked_at' => now(), 'revoked_by_user_id' => $by->id, 'revoke_reason' => trim($reason)])->save();
            if ($row->role === Role::EmployerAdmin) {
                app(Invitations::class)->revokeAllMadeBy($row->user, $row->organization_id, $by);
            }
            app(CurrentOrganization::class)->forget();

            return $row;
        });
    }

    /** The platform admin, or the HR admin acting for this membership's employer (employee and HR admin rows only). */
    public static function mayRemove(OrganizationMembership $membership, User $by): bool
    {
        if ($by->isReadOnly()) {
            return false;
        }
        if ($by->hasRole(Role::PlatformAdmin)) {
            return true;
        }

        return $membership->organization_type === OrganizationMembership::TYPE_EMPLOYER
            && in_array($membership->role, [Role::Employee, Role::EmployerAdmin], true)
            && app(CurrentOrganization::class)->forRole(Role::EmployerAdmin, $by)?->organization_id === $membership->organization_id;
    }
}
