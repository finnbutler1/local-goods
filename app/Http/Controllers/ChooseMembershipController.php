<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\OrganizationMembership;
use App\Support\CurrentOrganization;
use App\Support\ViewAs;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * "Choose where to go" (ADR 0047 §5, step 5): a login with more than one
 * active membership picks which organization it works for. The choice lives
 * in the session (CurrentOrganization::SESSION_KEY) and is re-checked on
 * every request (ResolveMembership). The Account menu's "Switch to …"
 * buttons post here too. Only the login's own active memberships can be
 * chosen: any other id is a 404 and the session is unchanged. Judges have
 * no memberships and never get here.
 */
class ChooseMembershipController extends Controller
{
    public function __construct(private CurrentOrganization $current) {}

    /** Where /dashboard (Fortify's home after sign-in) sends each login. */
    public function dashboard(Request $request): Response
    {
        $user = $request->user();
        if ($user->isReadOnly()) {
            return redirect()->route(Role::Judge->dashboardRoute());
        }
        if ($this->current->needsChoice($user)) {
            return redirect()->route('choose');
        }

        $role = $user->actingRole();

        return $role === null
            ? response()->view('auth.not-linked', status: 403)
            : redirect()->route($this->current->current($user)?->homeRoute() ?? $role->dashboardRoute());
    }

    public function show(Request $request): Response
    {
        $user = $request->user();
        abort_if($user->isReadOnly(), 404);

        $active = $this->current->active($user);
        if ($active->isEmpty()) {
            return response()->view('auth.not-linked', status: 403);
        }
        if ($active->count() === 1) {
            return redirect()->route($active->first()->homeRoute());
        }

        return response()->view('auth.choose', [
            'memberships' => $active,
            'current' => $this->current->needsChoice($user) ? null : $this->current->current($user),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_if($user->isReadOnly(), 404);

        $id = $request->validate(['membership_id' => ['required', 'integer']])['membership_id'];
        /** @var OrganizationMembership|null $membership */
        $membership = $this->current->active($user)->firstWhere('id', (int) $id);
        abort_if($membership === null, 404);

        $request->session()->put(CurrentOrganization::SESSION_KEY, $membership->id);
        $this->current->forget();

        $intended = $request->session()->pull('url.intended');
        $to = is_string($intended) && $this->pageAllows($intended, $membership->role)
            ? $intended
            : route($membership->homeRoute());

        return redirect()->to($to)->with('status', 'Now working as '.$membership->roleLabel().' at '.$membership->organizationName().'.');
    }

    /** True if the page at $url (one of ours) lets $role in, or names no role. */
    private function pageAllows(string $url, Role $role): bool
    {
        try {
            $request = Request::create($url);
            if ($request->getHost() !== request()->getHost()) {
                return false;
            }
            $route = Route::getRoutes()->match($request);
            $request->setRouteResolver(fn () => $route);
        } catch (Throwable) {
            return false;
        }

        $roles = ViewAs::pageRoles($request);

        return $roles === [] || in_array($role, $roles, true);
    }
}
