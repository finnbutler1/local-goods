<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Providers\FortifyServiceProvider;
use App\Support\Confirmations;
use App\Support\RequiredTwoStep;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs on every Fortify route (config/fortify.php) and acts only on the
 * two-step sign-in ones:
 *
 * - Turning it on, confirming, turning it off and new recovery codes: only an
 *   account that may use it (User::mayUseTwoStepSignIn). The four shared demo
 *   logins and judges are refused here, on the server, whatever the page shows.
 * - Fortify's JSON pages for the QR code, the setup key and the recovery
 *   codes: always "not found". Our own page shows the QR code and key only
 *   while setup isn't finished, and recovery codes only once, right after
 *   they are made, so neither can be read back later.
 *
 * - New recovery codes, and turning it off once it is on: the request must
 *   carry its confirmation (App\Support\Confirmation), or it gets the page
 *   that asks and nothing changes. Fortify's own checks (password confirmation)
 *   still run after this.
 *
 * - Staff (App\Support\RequiredTwoStep) can't simply turn it off: they move to
 *   a new phone, which also needs a code from the old one or a recovery code.
 *
 * The sign-in code page (two-factor.login) is untouched.
 */
class GuardTwoStepSignIn
{
    public const MANAGE_ROUTES = [
        'two-factor.enable',
        'two-factor.confirm',
        'two-factor.disable',
        'two-factor.regenerate-recovery-codes',
    ];

    public const READ_BACK_ROUTES = [
        'two-factor.qr-code',
        'two-factor.secret-key',
        'two-factor.recovery-codes',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route()?->getName();

        if (in_array($route, self::READ_BACK_ROUTES, true)) {
            abort(404);
        }

        // Signed out: left to the route's own auth check, which sends them to log in.
        $user = $request->user();

        if (in_array($route, self::MANAGE_ROUTES, true) && $user && ! $user->mayUseTwoStepSignIn()) {
            abort(403, 'Two-step sign-in can\'t be turned on for this account.');
        }

        // A new key while it is on would swap the phone without a code from the old one.
        if ($route === 'two-factor.enable' && $user?->two_factor_confirmed_at !== null) {
            return redirect()->route('account.two-step')->with('error', 'Nothing changed: two-step sign-in is already on.');
        }

        // Staff must have it (ADR 0056), so for them turning it off is "Move to a new phone":
        // a code from the old phone or a recovery code, then straight back to setup.
        $moving = $route === 'two-factor.disable' && $user?->two_factor_confirmed_at !== null && app(RequiredTwoStep::class)->appliesTo($user);
        if ($moving && Date::now()->unix() - (int) $request->session()->get('auth.password_confirmed_at', 0) > (int) config('auth.password_timeout')) {
            return redirect()->guest(route('password.confirm'));   // the password first, so a code can't be tried without it
        }
        if ($moving && ($problem = $this->codeProblem($request, $user)) !== null) {
            return redirect()->route('account.two-step')->withErrors(['move_code' => $problem], 'moveTwoStep');
        }

        // Asked first (Confirmations): new recovery codes, and turning it off once it is on.
        // Cancelling an unfinished setup loses nothing, so it stays one click.
        $confirmation = match (true) {
            $user === null => null,
            $route === 'two-factor.regenerate-recovery-codes' => Confirmations::newRecoveryCodes(),
            $route === 'two-factor.disable' && ! $moving && $user->two_factor_confirmed_at !== null => Confirmations::turnOffTwoStep(),
            default => null,
        };
        if ($confirmation && ($ask = $confirmation->unconfirmed($request))) {
            return $ask;
        }

        return $next($request);
    }

    /** Null when the request carries a current code from the app or an unused recovery code; the password was already confirmed. */
    private function codeProblem(Request $request, User $user): ?string
    {
        $key = 'move-two-step|'.$user->id;
        if (RateLimiter::tooManyAttempts($key, FortifyServiceProvider::TWO_STEP_CODES_PER_MINUTE)) {
            return 'Too many tries. Wait a minute, then try again.';
        }
        RateLimiter::hit($key);

        $typed = $request->input('move_code');
        $typed = is_string($typed) ? trim($typed) : '';
        $valid = $typed !== '' && rescue(fn () => collect($user->recoveryCodes())->contains(fn ($code) => hash_equals($code, $typed))
            || (preg_match('/^\d{6}$/', $typed) === 1 && app(TwoFactorAuthenticationProvider::class)->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $typed)), false, false);

        return $valid ? null : 'That code didn\'t work. Enter the code your app shows now (each works once), or a recovery code you haven\'t used.';
    }
}
