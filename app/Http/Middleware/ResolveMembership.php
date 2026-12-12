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
 * - A login whose memberships have all been removed is signed out on its
 *   next request and sees a plain "Your access has ended" page.
 * - A session choice (membership_id) that is no longer one of the login's
 *   active memberships is dropped.
 * - On a page for any role (ADR 0047 step 5: every role page needs an
 *   active membership), the current membership must be for one of the
 *   page's roles:
 *   - no active membership at all: "You're not linked to an organization
 *     yet" (403), never another organization's data;
 *   - several and none chosen yet: /choose, then back to this page;
 *   - acting as another role, with a membership that fits this page:
 *     "Switch to …" (403, auth/switch-needed);
 *   - otherwise the role: middleware refuses (403).
 *
 * Judges have no membership and keep their read-only "view as". A sandbox
 * from an older template has no memberships table and is left alone.
 */
class ResolveMembership
{
    /** @var list<Role> every role but the judge's */
    public const ENFORCED_ROLES = [Role::PlatformAdmin, Role::BidAdmin, Role::EmployerAdmin, Role::Employee, Role::Merchant];

    public function __construct(private CurrentOrganization $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->current->forget();
        $user = $request->user();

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

        $active = $this->current->active($user);
        $chosen = $this->current->chosenId();
        if ($chosen !== null && ! $active->contains('id', $chosen)) {
            $request->session()->forget(CurrentOrganization::SESSION_KEY);
        }

        $pageRoles = array_values(array_filter(ViewAs::pageRoles($request), fn (Role $r) => in_array($r, self::ENFORCED_ROLES, true)));
        if ($pageRoles === []) {
            return $next($request);
        }

        if ($active->isEmpty()) {
            return response()->view('auth.not-linked', status: 403);
        }

        $fits = $active->filter(fn ($m) => in_array($m->role, $pageRoles, true))->values();
        if ($fits->isNotEmpty() && $this->current->needsChoice($user)) {
            return $request->isMethodSafe() ? redirect()->guest(route('choose')) : redirect()->route('choose');
        }

        $current = $this->current->current($user);
        if ($current !== null && ! $fits->contains('id', $current->id) && $fits->isNotEmpty()) {
            return response()->view('auth.switch-needed', ['current' => $current, 'memberships' => $fits], 403);
        }

        return $next($request);
    }
}
