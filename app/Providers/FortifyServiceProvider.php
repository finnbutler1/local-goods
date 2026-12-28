<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Http\Requests\SignInRequest;
use App\Http\Responses\GenericPasswordResetLinkResponse;
use App\Models\User;
use App\Support\PlainEmail;
use App\Support\RequiredTwoStep;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\LoginRequest;

/**
 * Login, logout, password reset and optional two-step sign-in come from Laravel Fortify. It has no
 * pages of its own: the views below use our design system. There is no
 * registration: accounts are created by an admin.
 */
class FortifyServiceProvider extends ServiceProvider
{
    public const AUTH_FORMS_PER_MINUTE = 10;

    /** Sign-in tries a minute for one account, from anywhere (the lockout lasts a minute at most). */
    public const LOGIN_TRIES_PER_ACCOUNT_PER_MINUTE = 5;

    /** Sign-in tries a minute from one IP address, whatever email is typed. */
    public const LOGIN_TRIES_PER_IP_PER_MINUTE = 10;

    public const TWO_STEP_CODES_PER_MINUTE = 5;

    public function register(): void
    {
        $this->app->bind(LoginRequest::class, SignInRequest::class);
        // Forgot password answers alike for every address (ADR 0047 step 10).
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, GenericPasswordResetLinkResponse::class);
        $this->app->bind(SuccessfulPasswordResetLinkRequestResponse::class, GenericPasswordResetLinkResponse::class);
    }

    public function boot(): void
    {
        Fortify::loginView(fn () => view('auth.login'));
        Fortify::requestPasswordResetLinkView(fn () => view('auth.forgot-password'));
        Fortify::resetPasswordView(fn (Request $request) => view('auth.reset-password', ['request' => $request]));
        // Asked for before the two-step sign-in page and its buttons (password.confirm).
        Fortify::confirmPasswordView(fn () => view('auth.confirm-password'));
        // The code page after the password, for accounts that turned two-step sign-in on.
        Fortify::twoFactorChallengeView(fn () => view('auth.two-factor-challenge'));
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);

        // Normal email + password check. Reviewers (judges) never use a
        // password: they sign in only with their magic link (ReviewerLinks).
        Fortify::authenticateUsing(function (Request $request) {
            $user = User::where('email', Str::lower($request->input(Fortify::username())))->first();

            if (! $user || $user->isReadOnly() || $user->isRevoked() || ! Hash::check($request->input('password'), $user->password)) {
                return null;
            }
            // Staff who still have to set up two-step sign-in go straight there: the password isn't asked twice in a row.
            if (! $user->hasEnabledTwoFactorAuthentication() && app(RequiredTwoStep::class)->appliesTo($user)) {
                $request->session()->passwordConfirmed();
            }

            return $user;
        });

        // Sign-in tries, two counts that both apply (Fortify advisory PKSA-z1cq-bhzt-f8td):
        // - per account: every way of typing an email that finds the same
        //   account (other case, spaces, characters the database collation
        //   ignores) shares one count, as Fortify 1.45 counts. With no account,
        //   the typed email, normalized. A minute at most, so a stranger can
        //   only hold a real account up briefly.
        // - per IP address, whatever email is typed.
        RateLimiter::for('login', function (Request $request) {
            $typed = $request->input(Fortify::username());
            // Too long to be an address: SignInRequest refuses it next, so it is never looked up.
            $typed = is_string($typed) && mb_strlen($typed) <= PlainEmail::MAX_LENGTH ? $typed : '';
            // The same lookup as authenticateUsing above, so the database decides what "the same account" is.
            $account = $typed === '' ? null : User::where('email', Str::lower($typed))->value('id');

            return [
                Limit::perMinute(self::LOGIN_TRIES_PER_ACCOUNT_PER_MINUTE)
                    ->by($account !== null ? 'login|account:'.$account : 'login|email:'.Str::transliterate(Str::lower($typed))),
                Limit::perMinute(self::LOGIN_TRIES_PER_IP_PER_MINUTE)->by('login|ip:'.$request->ip()),
            ];
        });

        // The two-step sign-in code: five tries a minute for each pending sign-in
        // (the account that just gave the right password), or per IP address
        // without one. The auth-forms limit below applies on top.
        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(self::TWO_STEP_CODES_PER_MINUTE)
            ->by('two-factor|'.($request->session()->get('login.id') ?: $request->ip())));

        // Every Fortify form post (password change and confirm, reset, logout,
        // and login on top of the limit above): ten a minute per person, or
        // per IP address when signed out, or on the shared public judge account
        // (one count per person there would lock out everyone using the link).
        // Pages (GET) are not limited.
        RateLimiter::for('auth-forms', fn (Request $request) => $request->isMethodSafe()
            ? Limit::none()
            : Limit::perMinute(self::AUTH_FORMS_PER_MINUTE)->by('auth-forms|'.($request->user()?->isPublicReviewer() ? $request->ip() : ($request->user()?->id ?: $request->ip()))));
    }
}
