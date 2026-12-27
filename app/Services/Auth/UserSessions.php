<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Sandbox\Sandbox;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Ends a login everywhere (ADR 0049). Sessions are rows in the database, so
 * deleting a user's rows signs those browsers out on their next request, and
 * a new remember token stops every "Keep me signed in" cookie.
 *
 * Called after a password change or reset, two-step sign-in going on or off,
 * and "Log out of all other devices". Plain logout is Fortify's: it destroys
 * that one session only, so the others on a shared demo login stay signed in.
 * Never inside a sandbox: its user ids are not live ones.
 */
class UserSessions
{
    /** This browser only: logout() would also change the remember token, and so end "Keep me logged in" elsewhere. */
    public function endThis(Request $request): void
    {
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /** Every session of this login, the current one included. */
    public function endAll(User $user): void
    {
        if (Sandbox::active()) {
            throw new LogicException('Sessions of live logins are never ended from inside a sandbox.');
        }

        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
        DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
    }

    /**
     * Every session but this browser's, which stays signed in under a new
     * session id: a copied cookie names the same session as this browser, so
     * leaving the id alone would leave the copy working.
     */
    public function endOthers(User $user, Request $request): void
    {
        $guard = Auth::guard('web');
        $remembered = Str::startsWith((string) $request->cookies->get($guard->getRecallerName()), $user->id.'|');

        $this->endAll($user);

        $request->session()->put('password_hash_web', $guard->hashPasswordForCookie($user->getAuthPassword()));
        $request->session()->regenerate(true);
        if ($remembered) {
            // As SessionGuard::queueRecallerCookie. Not guard->login(): that counts as a new visit and forgets the chosen membership.
            Cookie::queue(Cookie::forever($guard->getRecallerName(), implode('|', [
                $user->id, $user->getRememberToken(), $guard->hashPasswordForCookie($user->getAuthPassword()),
            ])));
        }
    }
}
