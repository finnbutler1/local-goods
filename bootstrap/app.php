<?php

use App\Http\Middleware\BlockJudgeWrites;
use App\Http\Middleware\EndReviewerSessions;
use App\Http\Middleware\EndStaffSessions;
use App\Http\Middleware\EnsureOrganizationKind;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\KeepPersonalContactsToAdjudication;
use App\Http\Middleware\NoCameraByDefault;
use App\Http\Middleware\RecordDownload;
use App\Http\Middleware\RequireCloudFrontOrigin;
use App\Http\Middleware\RequireSandbox;
use App\Http\Middleware\RequireTwoStepSignIn;
use App\Http\Middleware\ResolveMembership;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrackLastSeen;
use App\Http\Middleware\TrustCloudFront;
use App\Http\Middleware\UseAppUrl;
use App\Http\Middleware\UseSandbox;
use App\Services\Alerts\AlertFile;
use App\Services\Forms\PublicForms;
use App\Services\Sandbox\Sandbox;
use App\Support\OldWalletLinks;
use App\Support\PrivatePages;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Stripe's webhook: outside the web group, so no session, CSRF or user (ADR 0015).
        // /health too, so it answers while the database is down (ADR 0055).
        then: function () {
            Route::middleware('api')->group(base_path('routes/stripe.php'));
            Route::middleware([])->group(base_path('routes/health.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind CloudFront: production URLs use APP_URL, and the visitor's
        // real IP is believed only from CloudFront itself (ADR 0009).
        $middleware->prepend(UseAppUrl::class);
        // In production, only CloudFront may reach Beanstalk (kill switch: ORIGIN_VERIFY_ENFORCE).
        $middleware->prepend(RequireCloudFrontOrigin::class);
        $middleware->replace(TrustProxies::class, TrustCloudFront::class);
        $middleware->alias(['role' => EnsureUserHasRole::class, 'kind' => EnsureOrganizationKind::class, 'sandbox' => RequireSandbox::class, 'record-download' => RecordDownload::class]);
        // "Try it yourself" sandboxes (ADR 0045): after cookies are decrypted, before the session starts.
        $middleware->prependToPriorityList(before: StartSession::class, prepend: UseSandbox::class);
        $middleware->redirectGuestsTo(function (Request $request) {
            $keep = PrivatePages::is($request) ? OldWalletLinks::throughSignIn($request)[1] : '';

            return Sandbox::active() ? route('sandbox.home') : route('login').($keep === '' ? '' : '#'.$keep);
        });
        // A mail app's one-click unsubscribe (RFC 8058) posts with no session: the signature is the check (ADR 0047 step 10).
        $middleware->validateCsrfTokens(except: ['email/unsubscribe']);
        $middleware->append(NoCameraByDefault::class);
        $middleware->appendToGroup('web', [UseSandbox::class, EndReviewerSessions::class, RequireTwoStepSignIn::class, EndStaffSessions::class, ResolveMembership::class, BlockJudgeWrites::class, KeepPersonalContactsToAdjudication::class, TrackLastSeen::class, SecurityHeaders::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Alerts (ADR 0055): one line in a local file, as well as the usual log. Never throws.
        $exceptions->report(function (Throwable $e): bool {
            AlertFile::exception($e);
            if (! PrivatePages::is(request())) {
                return true;
            }
            // An employee's or resident's page: the log never says which shop, or who (ADR 0066). false = not the usual line as well.
            PrivatePages::log($e);

            return false;
        });
        // A pay code is never sent back to the page as old input (ADR 0026).
        $exceptions->dontFlash(['pay_code', 'token', 'reset_link', 'limits_password', 'password_again', 'move_password', 'move_code', 'codes_password', 'codes_code']);
        // A public form whose session expired comes back with its answers (ADR 0052), not the "page expired" page.
        $exceptions->render(fn (HttpException $e, Request $request) => $e->getStatusCode() === 419 && ! $request->expectsJson() ? PublicForms::expired($request) : null);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
