<?php

namespace App\Services\Invitations;

use App\Enums\Role;
use App\Models\District;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\User;
use App\Services\Sandbox\Sandbox;
use App\Support\CurrentOrganization;
use App\Support\DemoLogins;
use Illuminate\Database\Eloquent\Model;

/**
 * Who may invite whom (ADR 0047 §4, steps 6 and 7). One place, used by the
 * pages (to show or hide the form) and by Invitations (to refuse):
 *
 * | Organization | Invite for        | Who may invite                                              |
 * |--------------|-------------------|-------------------------------------------------------------|
 * | an employer  | employee          | its HR admin (acting for it now); the platform admin        |
 * | an employer  | HR admin          | its HR admin; a BID admin of its district; the platform admin |
 * | a merchant   | the merchant login| a BID admin of its district; the platform admin (approved and live shops only) |
 * | a district   | BID admin         | the platform admin                                          |
 *
 * "Acting for" is the login's current membership (CurrentOrganization), so
 * a BID admin who is also an HR admin somewhere invites as whichever they
 * are acting as now. Judges never invite. The shared demo logins can't on
 * the live site (like DemoLogins::mayChangeCreditSetting); inside a sandbox
 * they can. No employer is created here: BID invites are for employers that
 * already exist (employers join through self sign-up, step 8).
 */
final class InvitationRules
{
    /** The roles an employer invite can be for (the employer's People page). */
    public const ROLES = [Role::Employee, Role::EmployerAdmin];

    /** The roles an invite to each kind of organization can be for. */
    public const ROLES_FOR = [
        Employer::class => [Role::Employee, Role::EmployerAdmin],
        Merchant::class => [Role::Merchant],
        District::class => [Role::BidAdmin],
    ];

    public const NOT_ALLOWED = "You can't invite people to this organization.";

    public const INVITES_LOCKED = "The shared demo logins can't invite people on the live site, so the demo stays as it is. Try it yourself to make an invite.";

    public const MERCHANT_NOT_LIVE = "This shop isn't approved and live yet, so it can't have a login invite.";

    /** Null if $by may invite someone as $role to $organization, else the plain reason. */
    public static function refusal(User $by, Model $organization, ?Role $role = null): ?string
    {
        if ($by->isReadOnly() || $by->revoked_at !== null) {
            return self::NOT_ALLOWED;
        }
        if (! array_key_exists($organization::class, self::ROLES_FOR)) {
            return self::NOT_ALLOWED;
        }
        if ($role !== null && ! self::mayInviteAs($by, $organization, $role)) {
            return self::NOT_ALLOWED;
        }
        if (! self::managesInvitesFor($by, $organization)) {
            return self::NOT_ALLOWED;
        }
        if ($organization instanceof Merchant && ! $organization->isApprovedAndLive()) {
            return self::MERCHANT_NOT_LIVE;
        }
        if (! Sandbox::active() && DemoLogins::isSharedLogin($by)) {
            return self::INVITES_LOCKED;
        }

        return null;
    }

    public static function mayInvite(User $by, Model $organization, ?Role $role = null): bool
    {
        return self::refusal($by, $organization, $role) === null;
    }

    /**
     * True if $by looks after invites for $organization right now: the
     * platform admin (everything); an HR admin acting for that employer; a
     * BID admin acting for the employer's or merchant's district. Nobody but
     * the platform admin looks after a district's own invites. (Demo logins
     * still see their pending list; refusal() says why they can't invite.)
     */
    public static function managesInvitesFor(User $by, Model $organization): bool
    {
        if ($by->isReadOnly()) {
            return false;
        }
        if ($by->hasRole(Role::PlatformAdmin)) {
            return true;
        }

        $current = app(CurrentOrganization::class);
        $district = $current->forRole(Role::BidAdmin, $by)?->organization_id;
        $inDistrict = $district !== null && $organization->district_id !== null && (int) $district === (int) $organization->district_id;

        return match (true) {
            $organization instanceof Employer => $current->forRole(Role::EmployerAdmin, $by)?->organization_id === $organization->id || $inDistrict,
            $organization instanceof Merchant => $inDistrict,
            default => false,
        };
    }

    /**
     * Whether $by may invite for this role at all: the role must belong to
     * that kind of organization, and a BID admin invites only HR admins at
     * an employer (employees are the employer's to invite).
     */
    private static function mayInviteAs(User $by, Model $organization, Role $role): bool
    {
        if (! in_array($role, self::ROLES_FOR[$organization::class] ?? [], true)) {
            return false;
        }
        if ($by->hasRole(Role::PlatformAdmin) || ! $organization instanceof Employer) {
            return true;
        }

        $hrHere = app(CurrentOrganization::class)->forRole(Role::EmployerAdmin, $by)?->organization_id === $organization->id;

        return $hrHere || $role === Role::EmployerAdmin;
    }
}
