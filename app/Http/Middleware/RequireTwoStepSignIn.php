<?php

namespace App\Http\Middleware;

use App\Services\Auth\UserSessions;
use App\Support\CurrentOrganization;
use App\Support\RequiredTwoStep;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Two-step sign-in is required for staff (ADR 0056), checked on every request
 * rather than at sign-in, so no way of signing in can skip it:
 *
 * - no two-step yet: only the setup page, and what it needs, opens. Anything
 *   sent changes nothing;
 * - two-step on, but no code was given in this session (a "Keep me logged in"
 *   cookie, a session from before this rule, any future way of signing in):
 *   signed out, and asked to sign in again;
 * - a shared demo login or reviewer that somehow has real staff access:
 *   signed out and refused.
 */
class RequireTwoStepSignIn
{
    /** What opens before setup is finished: the setup itself, the password check in front of it, help and log out. */
    public const OPEN_ROUTES = [
        'account.two-step', 'two-factor.enable', 'two-factor.confirm', 'two-factor.disable',
        'password.confirm', 'password.confirm.store', 'password.confirmation',
        'staff-session.show', 'staff-session.stay', 'logout', 'faq', 'privacy', 'terms', 'contact', 'contact.store',
    ];

    public const SIGN_IN_AGAIN = 'Please log in again. Staff accounts enter a code each time they log in.';

    public const NOTHING_SENT = 'Nothing was sent or saved.';

    public const SET_UP_FIRST = 'Set up two-step sign-in first.';

    public function __construct(private RequiredTwoStep $required, private CurrentOrganization $current, private UserSessions $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->current->forget();   // read afresh on every request, like ResolveMembership after it
        $user = $request->user();
        if ($user === null || ! $this->required->appliesTo($user)) {
            return $next($request);
        }

        if ($this->required->misused($user)) {
            $this->sessions->endThis($request);

            return $request->expectsJson() ? response()->json(['message' => 'This login can\'t be used here.'], 403)
                : response()->view('auth.shared-login-refused', status: 403);
        }

        $nothingSent = $request->isMethodSafe() ? '' : ' '.self::NOTHING_SENT;

        if ($user->hasEnabledTwoFactorAuthentication()) {
            if (RequiredTwoStep::wasGiven($request->session(), $user)) {
                return $next($request);
            }
            $this->sessions->endThis($request);

            return $request->expectsJson() ? response()->json(['message' => self::SIGN_IN_AGAIN.$nothingSent], 401)
                : redirect()->route('login')->with('notice', self::SIGN_IN_AGAIN.$nothingSent);
        }

        if (in_array($request->route()?->getName(), self::OPEN_ROUTES, true)) {
            if ($request->routeIs('account.two-step', 'password.confirm')) {
                $request->session()->keep(['notice', 'status']);   // the password may be asked in between
            }

            return $next($request);
        }

        $request->session()->keep(['status']);   // "Welcome" after an invite

        return $request->expectsJson() ? response()->json(['message' => self::SET_UP_FIRST.$nothingSent], 403)
            : redirect()->route('account.two-step')->with('notice', self::SET_UP_FIRST.$nothingSent);
    }
}
