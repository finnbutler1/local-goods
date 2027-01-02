<?php

namespace App\Providers;

use App\Enums\Role;
use App\Http\Middleware\PrivateStartSession;
use App\Models\User;
use App\Services\Alerts\AlertFile;
use App\Services\Alerts\AlertProblems;
use App\Services\Audit\RecordSignIns;
use App\Services\Auth\ResetAccountProvider;
use App\Services\Auth\SessionRecords;
use App\Services\Auth\UserSessions;
use App\Services\Geo\DcMarGeocoder;
use App\Services\Geo\Geocoder;
use App\Services\Payments\NoticeSafeStripeGateway;
use App\Services\Payments\StripeGateway;
use App\Services\Payments\StripeSdkGateway;
use App\Services\Sandbox\Sandbox;
use App\Services\Sandbox\SandboxFiles;
use App\Services\Sandbox\SandboxUserProvider;
use App\Services\Solvency\SolvencyGuard;
use App\Support\AppUrl;
use App\Support\CurrentOrganization;
use App\Support\DemoLogins;
use App\Support\DemoMailGuard;
use App\Support\PlainEmailValidator;
use App\Support\ProductionConfig;
use App\Support\RequiredTwoStep;
use App\Support\ReviewTimes;
use App\Support\StaffTimeout;
use Egulias\EmailValidator\EmailValidator;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;

class AppServiceProvider extends ServiceProvider
{
    public const PUBLIC_FEEDBACK_PER_MINUTE = 3;

    public const PUBLIC_FEEDBACK_PER_DAY = 20;

    public const DISTRICT_CHECKS_PER_MINUTE = 20;

    public const REDEEM_PER_MINUTE = 10;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One per run, so the daily summary knows what the look for problems couldn't read (ADR 0055).
        $this->app->scoped(AlertProblems::class);
        $this->app->scoped(ReviewTimes::class);
        // Only ever reached in Stripe test mode; tests bind a fake (ADR 0015).
        // Wrapped so a Stripe notice can never crash a request (StripeNotices).
        // One per request: it counts nested money operations so each is checked once (ADR 0033).
        $this->app->singleton(SolvencyGuard::class);
        $this->app->singleton(StripeGateway::class, fn ($app) => new NoticeSafeStripeGateway($app->make(StripeSdkGateway::class)));
        // The session's "previous page" never says which shop someone looked at (ADR 0066).
        $this->app->singleton(StartSession::class, fn ($app) => new PrivateStartSession($app->make(SessionManager::class), fn () => $app->make(CacheFactory::class)));
        // DC's Master Address Repository (ADR 0031); tests fake its HTTP answers.
        $this->app->bind(Geocoder::class, DcMarGeocoder::class);
        // Every "email" rule accepts plain addresses only, Fortify's forms included.
        $this->app->bind(EmailValidator::class, PlainEmailValidator::class);
        // "Try it yourself" sandboxes (ADR 0045): one per request at most.
        $this->app->singleton(Sandbox::class);
        // "My organization" for this request (ADR 0047); ResolveMembership re-reads it every request.
        $this->app->singleton(CurrentOrganization::class);
        $this->app->singleton(SandboxFiles::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Production is reached through CloudFront over HTTPS: links built
        // anywhere, artisan commands included, use APP_URL (see UseAppUrl).
        if ($this->app->isProduction()) {
            AppUrl::force();
        }

        // Production never shows debug pages, even if APP_DEBUG slipped through the deploy check.
        ProductionConfig::forceDebugOff();

        // No email ever goes to a demo account's fictional domain, in any
        // environment (DemoMailGuard). No switch turns this off.
        Event::listen(MessageSending::class, [DemoMailGuard::class, 'onMessageSending']);
        // Alerts (ADR 0055): both only add a line to a local file, and never throw.
        Event::listen(fn (MessageLogged $event) => AlertFile::logged($event->message));
        Event::listen(fn (ScheduledTaskFailed $event) => AlertFile::scheduled((string) $event->task->command));
        Event::listen(NotificationSending::class, [DemoMailGuard::class, 'onNotificationSending']);

        // The sandbox guard's users (ADR 0045): only sandbox logins, only inside a sandbox.
        Auth::provider('sandbox', fn ($app, array $config) => new SandboxUserProvider($app['hash'], $config['model']));

        // Password resets also find an account by its personal address (ADR 0061).
        Auth::provider('reset-accounts', fn ($app, array $config) => new ResetAccountProvider($app['hash'], $config['model']));

        // The database session driver, without IP address or browser string, and with no user id for sandbox logins (ADR 0049).
        Session::extend('database', fn ($app) => new SessionRecords(
            DB::connection(config('session.connection')), config('session.table'), config('session.lifetime'), $app));

        // A changed password, or two-step sign-in going on or off, ends that login's other sessions;
        // a password reset ends them all (ADR 0049). Cancelling an unfinished setup changes no sign-in.
        Event::listen(fn (PasswordUpdatedViaController $event) => app(UserSessions::class)->endOthers($event->user, request()));
        Event::listen(fn (PasswordReset $event) => app(UserSessions::class)->endAll($event->user));
        Event::listen(fn (TwoFactorAuthenticationConfirmed $event) => app(UserSessions::class)->endOthers($event->user, request()));
        Event::listen(function (TwoFactorAuthenticationDisabled $event) {
            if ($event->user->wasChanged('two_factor_confirmed_at')) {
                app(UserSessions::class)->endOthers($event->user, request());
            }
        });

        // A staff sign-in starts its 30 minutes and 12 hours (StaffTimeout). A "Keep me logged in" visit doesn't: EndStaffSessions ends it.
        Event::listen(function (Login $event) {
            if ($event->guard === 'web' && request()->hasSession()) {
                StaffTimeout::start(request()->session());
            }
        });
        // This session gave a code, so staff pages open in it (ADR 0056, RequireTwoStepSignIn). The only two places that say so.
        Event::listen(fn (ValidTwoFactorAuthenticationCodeProvided $event) => RequiredTwoStep::markGiven(request()->session(), $event->user));
        Event::listen(fn (TwoFactorAuthenticationConfirmed $event) => RequiredTwoStep::markGiven(request()->session(), $event->user));

        // Staff sign-ins, passwords and two-step changes, in the audit log (ADR 0056).
        Event::subscribe(RecordSignIns::class);

        // Who may change what. Judges pass none of these; BlockJudgeWrites
        // also stops them at the door, so both layers must agree.
        // Reset demo: local and tests only (config demo.reset_enabled), never in
        // production, whoever asks: the live demo's examples can't be rebuilt.
        Gate::define('reset-demo', fn (User $user) => $user->hasRole(Role::BidAdmin, Role::PlatformAdmin)
            && config('demo.reset_enabled') === true
            && ! app()->isProduction());
        // Admins only: one real AI call per press (ADR 0016). Judges never see or use it.
        Gate::define('run-collusion-example', fn (User $user) => $user->hasRole(Role::BidAdmin, Role::PlatformAdmin));
        Gate::define('decide-merchant-eligibility', fn (User $user) => $user->hasRole(Role::BidAdmin, Role::PlatformAdmin));
        // Merchant applications (ADR 0031): a person at the BID decides; the AI only suggests.
        Gate::define('decide-merchant-applications', fn (User $user) => $user->hasRole(Role::BidAdmin, Role::PlatformAdmin));
        Gate::define('decide-employer-applications', fn (User $user) => $user->hasRole(Role::BidAdmin, Role::PlatformAdmin));
        Gate::define('redeem', fn (User $user) => $user->hasRole(Role::Employee));
        // The merchant's own login confirms pay codes at the counter (ADR 0026).
        Gate::define('take-payments', fn (User $user) => $user->hasRole(Role::Merchant));
        Gate::define('manage-employer-program', fn (User $user) => $user->hasRole(Role::EmployerAdmin));
        // Asking for a correction moves no money (ADR 0028). Judges and personal contacts never ask.
        Gate::define('request-corrections', fn (User $user) => $user->hasRole(Role::Employee, Role::Merchant, Role::EmployerAdmin));
        // Deciding one moves money, so only the platform operator decides; the BID admin and judges view.
        Gate::define('decide-corrections', fn (User $user) => $user->hasRole(Role::PlatformAdmin));
        // The merchant fee setting (ADR 0029) changes money on every new sale: the platform operator only.
        Gate::define('change-merchant-fee', fn (User $user) => $user->hasRole(Role::PlatformAdmin));
        // The automatic payment limits (ADR 0053): a real platform admin only, never in a sandbox. Raising one also asks for the password.
        Gate::define('change-payment-limits', fn (User $user) => $user->hasRole(Role::PlatformAdmin) && ! $user->isReadOnly()
            && ! DemoLogins::isSharedLogin($user) && ! Sandbox::active());
        // The current limits on Fraud Review: the people who decide what waits, never judges, employees or merchants.
        Gate::define('see-payment-limits', fn (User $user) => $user->hasRole(Role::BidAdmin, Role::PlatformAdmin) && ! $user->isReadOnly());
        // Running the solvency check by hand (ADR 0033) reads the ledger and stores the result: the platform operator only.
        // Neither inside a sandbox (ADR 0045): those routes are not part of it.
        Gate::define('run-solvency-check', fn (User $user) => $user->hasRole(Role::PlatformAdmin) && ! Sandbox::active());
        // Moving earned money to Local Goods Operating (ADR 0034): platform admin only.
        Gate::define('sweep-operating-funds', fn (User $user) => $user->hasRole(Role::PlatformAdmin) && ! Sandbox::active());
        // Confirming a shop before it goes live (ADR 0058): a real platform admin only, never in a sandbox.
        Gate::define('confirm-shops', fn (User $user) => $user->hasRole(Role::PlatformAdmin) && ! $user->isReadOnly()
            && ! DemoLogins::isSharedLogin($user) && ! Sandbox::active());
        // Collect, Cover, Pay again and Record from Stripe (ADR 0051): a real platform admin only, never a judge, a shared demo login or a sandbox.
        Gate::define('settle-stripe-changes', fn (User $user) => $user->hasRole(Role::PlatformAdmin) && ! $user->isReadOnly()
            && ! DemoLogins::isSharedLogin($user) && ! Sandbox::active());
        // The BID partnership (ADR 0031): the BID admin or the platform operator changes it; judges read it.
        // The BID annual program fee (ADR 0044): the BID pays it (Stripe test mode); the platform operator sets
        // the district's size and start date and writes notes. Judges never pay, set or note.
        Gate::define('pay-bid-program-fee', fn (User $user) => $user->hasRole(Role::BidAdmin) && ! $user->isReadOnly());
        Gate::define('set-district-program', fn (User $user) => $user->hasRole(Role::PlatformAdmin) && ! $user->isReadOnly());
        Gate::define('note-bid-program-fee', fn (User $user) => $user->hasRole(Role::PlatformAdmin) && ! $user->isReadOnly());
        Gate::define('change-partnership', fn (User $user) => $user->hasRole(Role::BidAdmin, Role::PlatformAdmin));
        Gate::define('manage-reviewers', fn (User $user) => $user->hasRole(Role::PlatformAdmin));
        Gate::define('manage-feedback', fn (User $user) => $user->hasRole(Role::PlatformAdmin));
        Gate::define('manage-contact-messages', fn (User $user) => $user->hasRole(Role::PlatformAdmin));
        Gate::define('send-test-email', fn (User $user) => $user->hasRole(Role::PlatformAdmin) && ! $user->isReadOnly());
        // The audit log (ADR 0056): a real platform admin only, never a shared demo login or a sandbox.
        Gate::define('see-audit-log', fn (User $user) => $user->hasRole(Role::PlatformAdmin) && ! $user->isReadOnly()
            && ! DemoLogins::isSharedLogin($user) && ! Sandbox::active());
        // A sample alert to the address in ALERT_EMAIL (ADR 0055): a real platform admin only, never a judge, a shared demo login or a sandbox.
        Gate::define('send-sample-alert', fn (User $user) => $user->hasRole(Role::PlatformAdmin) && ! $user->isReadOnly()
            && ! DemoLogins::isSharedLogin($user) && ! Sandbox::active());
        Gate::define('manage-changelog', fn (User $user) => $user->hasRole(Role::PlatformAdmin));
        Gate::define('manage-adjudication', fn (User $user) => $user->hasRole(Role::PlatformAdmin));
        // The one write some judges may make: blind votes on eval cases (ADR 0011).
        Gate::define('adjudicate', fn (User $user) => $user->canAdjudicate());

        // Feedback: the shared public reviewer is anyone with the README link,
        // so it gets a tighter limit per visitor IP. Named reviewers and staff
        // get a roomier one per person.
        RateLimiter::for('feedback', fn (Request $request) => $request->user()?->isPublicReviewer()
            ? [
                Limit::perMinute(self::PUBLIC_FEEDBACK_PER_MINUTE)->by('public-feedback-minute|'.$request->ip()),
                Limit::perDay(self::PUBLIC_FEEDBACK_PER_DAY)->by('public-feedback-day|'.$request->ip()),
            ]
            : Limit::perMinute(10)->by('feedback|'.($request->user()?->id ?: $request->ip())));

        // Each redemption is one Redemption Fraud Detection call to Claude.
        // Each address check asks DC's address service; looking at the map asks nothing (ADR 0031).
        RateLimiter::for('district-check', fn (Request $request) => $request->filled('address')
            ? Limit::perMinute(self::DISTRICT_CHECKS_PER_MINUTE)->by('district-check|'.$request->ip())
            : Limit::none());
        RateLimiter::for('redeem', fn (Request $request) => Limit::perMinute(self::REDEEM_PER_MINUTE)->by('redeem|'.($request->user()?->id ?: $request->ip())));

        // "What's new since your last visit" compares against previous_visit_at.
        Event::listen(function (Login $event) {
            $event->user->forceFill([
                'first_login_at' => $event->user->first_login_at ?? now(),
                'previous_visit_at' => $event->user->last_seen_at,
                'last_seen_at' => now(),
            ])->saveQuietly();

            // A new sign-in starts with no organization chosen (ADR 0047 step 5): one membership
            // is used at once, several go to "Choose where to go".
            if (request()->hasSession()) {
                request()->session()->forget(CurrentOrganization::SESSION_KEY);
            }
            app(CurrentOrganization::class)->forget();
        });
    }
}
