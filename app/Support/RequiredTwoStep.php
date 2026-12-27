<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Sandbox\Sandbox;
use Illuminate\Contracts\Session\Session;

/**
 * Who must use two-step sign-in, and whether this session gave a code (ADR
 * 0056). Anyone with active platform admin, BID admin or HR admin access,
 * whichever role they are using now. There is no switch: a switch would be a
 * way around it. The only exemptions:
 *
 * - inside a sandbox: its own sign-in and its own database file, never a live
 *   account (App\Http\Middleware\UseSandbox);
 * - a shared demo login (DemoLogins), while everything it can open is a
 *   fictional demo organization, and never as platform admin.
 *
 * A shared login given access to anything else, or a reviewer given any staff
 * access, is misused(): neither can ever have a code, so it is refused.
 */
class RequiredTwoStep
{
    public const ROLES = [Role::PlatformAdmin, Role::BidAdmin, Role::EmployerAdmin];

    /** Session key: the id of the account that gave a code in this session. */
    public const SESSION_KEY = 'two_step_given_by';

    public function __construct(private CurrentOrganization $current) {}

    public function appliesTo(?User $user): bool
    {
        return $user !== null && ! Sandbox::active() && $this->hasStaffAccess($user) && ! $this->isDemoOnly($user);
    }

    /** Staff access on a login that can never have two-step sign-in. */
    public function misused(User $user): bool
    {
        return $this->appliesTo($user) && ! $user->mayUseTwoStepSignIn();
    }

    public static function markGiven(Session $session, User $user): void
    {
        $session->put(self::SESSION_KEY, $user->id);
    }

    public static function wasGiven(Session $session, User $user): bool
    {
        return $session->get(self::SESSION_KEY) === $user->id;
    }

    /** Any active staff access, shared demo logins included. */
    public function hasStaffAccess(User $user): bool
    {
        return $this->current->active($user)->contains(fn (OrganizationMembership $m) => in_array($m->role, self::ROLES, true));
    }

    private function isDemoOnly(User $user): bool
    {
        return DemoLogins::isSharedLogin($user)
            && $this->current->active($user)->every(fn (OrganizationMembership $m) => $m->organization_type !== OrganizationMembership::TYPE_PLATFORM
                && ($m->employer() ?? $m->district() ?? $m->merchant())?->is_demo !== false);
    }
}
