<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use App\Services\Sandbox\Sandbox;
use App\Support\CurrentOrganization;
use App\Support\ViewAs;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the signed-in login's memberships afresh on every request (ADR 0047
 * §2.1), like EndReviewerSessions does for judges:
 *
 * - A login whose memberships have all been revoked is signed out on its
 *   next request and sees a plain "Your access has ended" page.
 * - On a page for an enforced role, a login with no active membership of
 *   that role sees "You're not linked to an organization yet" (403), never
 *   another organization's data.
 *
 * Only the employer pages are enforced in step 1, because only they read
 * the membership. Step 2 adds the BID admin (district membership), step 5
 * every role (TenantIsolationTest::KNOWN_MEMBERSHIP_GAPS lists the rest).
 * Judges have no membership and keep their read-only "view as".
 */
class ResolveMembership
{
    /** @var list<Role> */
    public const ENFORCED_ROLES = [Role::EmployerAdmin];

    public function __construct(private CurrentOrganization $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->current->forget();
        $user = $request->user();

        // A sandbox from an older template has no memberships table; it only offers Start over and Exit (UseSandbox).
        if ($user === null || $user->isReadOnly() || app(Sandbox::class)->isOutOfDate()) {
            return $next($request);
        }

        $memberships = $this->current->memberships($user);

        if ($memberships->isNotEmpty() && $memberships->every(fn ($m) => ! $m->isActive())) {
            Auth::guard()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $this->current->forget();

            return response()->view('auth.membership-ended', status: 403);
        }

        $role = $user->role;
        if (in_array($role, self::ENFORCED_ROLES, true)
            && in_array($role, ViewAs::pageRoles($request), true)
            && $this->current->forRole($role, $user) === null) {
            return response()->view('auth.not-linked', status: 403);
        }

        return $next($request);
    }
}
