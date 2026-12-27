<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Providers\FortifyServiceProvider;
use App\Support\Confirmations;
use App\Support\PasswordAgain;
use App\Support\RequiredTwoStep;
use Closure;
use Illuminate\Http\Request;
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
 * - New recovery codes: the password and a current code or an unused recovery
 *   code in the same request, for everyone.
 * - Turning it off once it is on: the request must
 *   carry its confirmation (App\Support\Confirmation), or it gets the page
 *   that asks and nothing changes. Fortify's own checks (password confirmation)
 *   still run after this.
 *
 * - Staff (App\Support\RequiredTwoStep) can't simply turn it off: they move to
 *   a new phone, which needs the same.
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

    public const MOVE_BAG = 'moveTwoStep';

    public const NEW_CODES_BAG = 'newRecoveryCodes';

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

        // The password and a code, typed in the form itself, every time (ADR 0056): new recovery codes for everyone,
        // because one of them could then move the account to another phone; and "Move to a new phone", which is what
        // turning it off means for staff. Then straight back to setup.
        $on = $user !== null && $user->two_factor_confirmed_at !== null;
        $moving = $on && $route === 'two-factor.disable' && app(RequiredTwoStep::class)->appliesTo($user);
        if ($moving || ($on && $route === 'two-factor.regenerate-recovery-codes')) {
            [$prefix, $bag] = $moving ? ['move', self::MOVE_BAG] : ['codes', self::NEW_CODES_BAG];
            // The password first, so a code can't be tried without it.
            $problem = ($p = PasswordAgain::problem($user, $request->input($prefix.'_password'))) !== null ? [$prefix.'_password' => $p]
                : (($c = $this->codeProblem($request, $user, $prefix.'_code')) !== null ? [$prefix.'_code' => $c] : null);
            if ($problem !== null) {
                return redirect()->route('account.two-step')->withErrors($problem, $bag);
            }
            $request->session()->passwordConfirmed();

            return $next($request);
        }

        // New recovery codes when it isn't on: there are none to replace.
        if ($user && $route === 'two-factor.regenerate-recovery-codes') {
            return redirect()->route('account.two-step')->with('error', 'Nothing changed: two-step sign-in is not on.');
        }

        // Asked first (Confirmations): turning it off once it is on.
        // Cancelling an unfinished setup loses nothing, so it stays one click.
        if ($on && $route === 'two-factor.disable' && ($ask = Confirmations::turnOffTwoStep()->unconfirmed($request))) {
            return $ask;
        }

        return $next($request);
    }

    /** Null when the request carries a current code from the app or an unused recovery code; the password was already confirmed. */
    private function codeProblem(Request $request, User $user, string $field): ?string
    {
        $key = 'two-step-code-again|'.$user->id;
        if (RateLimiter::tooManyAttempts($key, FortifyServiceProvider::TWO_STEP_CODES_PER_MINUTE)) {
            return 'Too many tries. Wait a minute, then try again.';
        }
        RateLimiter::hit($key);

        $typed = $request->input($field);
        $typed = is_string($typed) ? trim($typed) : '';
        $valid = $typed !== '' && rescue(fn () => collect($user->recoveryCodes())->contains(fn ($code) => hash_equals($code, $typed))
            || (preg_match('/^\d{6}$/', $typed) === 1 && app(TwoFactorAuthenticationProvider::class)->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $typed)), false, false);

        return $valid ? null : 'That code didn\'t work. Enter the code your app shows now (each works once), or a recovery code you haven\'t used.';
    }
}
