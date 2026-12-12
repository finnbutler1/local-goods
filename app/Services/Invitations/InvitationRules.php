<?php

namespace App\Services\Invitations;

use App\Enums\Role;
use App\Models\Employer;
use App\Models\User;
use App\Services\Sandbox\Sandbox;
use App\Support\CurrentOrganization;
use App\Support\DemoLogins;

/**
 * Who may invite whom (ADR 0047 §4, step 6). One place, used by the pages
 * (to show or hide the form) and by Invitations (to refuse):
 *
 * - an employer admin: employees and other employer admins of the employer
 *   they are acting for now (their current membership), nothing else;
 * - the platform admin: the same two roles, for any employer;
 * - nobody else in this step (BID invites are step 7).
 *
 * Judges never invite. The shared demo logins can't on the live site (like
 * DemoLogins::mayChangeCreditSetting); inside a sandbox they can.
 */
final class InvitationRules
{
    /** The roles an invite can be for in this step. */
    public const ROLES = [Role::Employee, Role::EmployerAdmin];

    public const NOT_ALLOWED = "You can't invite people to this employer.";

    public const INVITES_LOCKED = "The shared demo logins can't invite people on the live site, so the demo stays as it is. Try it yourself to make an invite.";

    /** Null if $by may invite someone as $role to $employer, else the plain reason. */
    public static function refusal(User $by, Employer $employer, ?Role $role = null): ?string
    {
        if ($by->isReadOnly() || $by->revoked_at !== null) {
            return self::NOT_ALLOWED;
        }
        if ($role !== null && ! in_array($role, self::ROLES, true)) {
            return self::NOT_ALLOWED;
        }
        if (! self::managesInvitesFor($by, $employer)) {
            return self::NOT_ALLOWED;
        }
        if (! Sandbox::active() && DemoLogins::isSharedLogin($by)) {
            return self::INVITES_LOCKED;
        }

        return null;
    }

    public static function mayInvite(User $by, Employer $employer, ?Role $role = null): bool
    {
        return self::refusal($by, $employer, $role) === null;
    }

    /**
     * True if $by looks after $employer's people right now: the platform
     * admin, or an HR admin whose current membership is that employer's.
     * (Demo logins still see their pending list; refusal() says why they
     * can't make new invites.)
     */
    public static function managesInvitesFor(User $by, Employer $employer): bool
    {
        if ($by->isReadOnly()) {
            return false;
        }
        if ($by->hasRole(Role::PlatformAdmin)) {
            return true;
        }

        return app(CurrentOrganization::class)->forRole(Role::EmployerAdmin, $by)?->organization_id === $employer->id;
    }
}
