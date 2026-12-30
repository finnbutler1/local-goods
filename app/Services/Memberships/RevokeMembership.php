<?php

namespace App\Services\Memberships;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Auth\SignInEmail;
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
 * Who may remove:
 * - the platform admin: any membership;
 * - an employer admin (ADR 0047 step 6): employee and HR admin memberships
 *   of the employer they are acting for now;
 * - a BID admin (step 7): HR admin memberships of employers and merchant
 *   logins of merchants in the district they are acting for now, and their
 *   own BID admin access there. Never employees or other BID admins.
 *
 * An employer or district is never left without its admin by one removing
 * themselves. Removing an HR or BID admin also revokes the open invites
 * they made with that access.
 */
class RevokeMembership
{
    public const NOT_ALLOWED = "You can't remove this access.";

    public const OWN_LAST_EMPLOYER_ADMIN = "You're this employer's only HR admin, so you can't remove your own access. Invite another HR admin first.";

    public const OWN_LAST_DISTRICT_ADMIN = "You're this district's only BID admin, so you can't remove your own access. Invite another BID admin first.";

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

            if ($row->user_id === $by->id && $row->role === Role::BidAdmin) {
                $adminsLeft = OrganizationMembership::where('organization_type', OrganizationMembership::TYPE_DISTRICT)
                    ->where('organization_id', $row->organization_id)->where('role', Role::BidAdmin->value)
                    ->active()->lockForUpdate()->count();
                if ($adminsLeft <= 1) {
                    throw new InvalidArgumentException(self::OWN_LAST_DISTRICT_ADMIN);
                }
            }

            $row->forceFill(['revoked_at' => now(), 'revoked_by_user_id' => $by->id, 'revoke_reason' => trim($reason)])->save();
            $invites = 0;
            if (in_array($row->role, [Role::EmployerAdmin, Role::BidAdmin], true)) {
                $invites = app(Invitations::class)->revokeAllMadeBy($row->user, $row, $by);
            }
            // Their old employer may control this mailbox now: no link that opens the account goes there (ADR 0061).
            if ($row->role === Role::Employee) {
                app(SignInEmail::class)->stopTrusting($row->user);
                if (($wallet = Employee::where('employer_id', $row->organization_id)->where('user_id', $row->user_id)->first()) !== null) {
                    $invites = app(Invitations::class)->revokeAllFor($wallet, $by);
                }
            }
            // Before the memberships are read again: someone removing their own access is still written with the role they had.
            AuditLog::record(AuditAction::AccessRemoved, $by, $row, ['role' => $row->role->value, 'organization_type' => $row->organization_type,
                'organization_id' => $row->organization_id, 'user_id' => $row->user_id, 'invites_revoked' => $invites]);
            app(CurrentOrganization::class)->forget();

            return $row;
        });
    }

    /** See the class comment: the platform admin; an HR admin in their employer; a BID admin in their district. */
    public static function mayRemove(OrganizationMembership $membership, User $by): bool
    {
        if ($by->isReadOnly()) {
            return false;
        }
        if ($by->hasRole(Role::PlatformAdmin)) {
            return true;
        }

        $current = app(CurrentOrganization::class);
        if ($membership->organization_type === OrganizationMembership::TYPE_EMPLOYER
            && in_array($membership->role, [Role::Employee, Role::EmployerAdmin], true)
            && $current->forRole(Role::EmployerAdmin, $by)?->organization_id === $membership->organization_id) {
            return true;
        }

        $district = $current->forRole(Role::BidAdmin, $by)?->organization_id;

        return $district !== null && self::inDistrict($membership, (int) $district, $by);
    }

    /** The district rows a BID admin may remove: HR admins, merchant logins, and their own BID access. */
    private static function inDistrict(OrganizationMembership $membership, int $district, User $by): bool
    {
        return match (true) {
            $membership->organization_type === OrganizationMembership::TYPE_EMPLOYER && $membership->role === Role::EmployerAdmin => (int) Employer::whereKey($membership->organization_id)->value('district_id') === $district,
            $membership->organization_type === OrganizationMembership::TYPE_MERCHANT && $membership->role === Role::Merchant => (int) Merchant::whereKey($membership->organization_id)->value('district_id') === $district,
            $membership->organization_type === OrganizationMembership::TYPE_DISTRICT && $membership->role === Role::BidAdmin => (int) $membership->organization_id === $district && $membership->user_id === $by->id,
            default => false,
        };
    }
}
