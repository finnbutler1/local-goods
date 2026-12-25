<?php

namespace App\Services\Forms;

use App\Http\Controllers\ContactController;
use App\Http\Controllers\Districts\ApplyController;
use App\Http\Controllers\Employers\ApplyController as EmployerApplyController;
use App\Http\Middleware\EnsureEmployerSignupEnabled;
use App\Http\Middleware\SecurityHeaders;
use App\Models\FormSubmission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * The forms anyone can send without an account (ADR 0052). A visitor whose
 * session has expired, or whose browser blocks cookies, gets the same form
 * back at once with what they typed. It is shown in this response, never by
 * a redirect: a redirect keeps the answers in the session, which is exactly
 * what such a visitor doesn't have.
 */
final class PublicForms
{
    /** Route => the controller whose create() shows its form. */
    public const PAGES = [
        'contact.store' => ContactController::class,
        'apply.store' => ApplyController::class,
        'employers.apply.store' => EmployerApplyController::class,
    ];

    /** Marks a form that was already shown again once: with no session this time either, cookies are blocked. */
    public const SHOWN_AGAIN = 'form_shown_again';

    public const EXPIRED = 'Nothing was sent. This page was open too long, or your browser blocks cookies. Your answers are still here: check them and send it again.';

    public const BLOCKED = 'Nothing was sent. Your browser blocks cookies, and this form needs one. Your answers are still here: allow cookies for this site, then send it again. Or email us at %s.';

    public const ARRIVED = 'You already sent this form and it arrived, so it was not sent again. Only send the one below if you want to send another.';

    public static function has(Request $request): bool
    {
        return isset(self::PAGES[$request->route()?->getName()]);
    }

    /** The form again for a visitor we don't recognise, or null. Call it before validating, which redirects. */
    public static function lost(Request $request): ?Response
    {
        return Auth::check() || FormKey::knowsVisitor() ? null : self::again($request, self::whyLost($request));
    }

    /** Laravel refused the form because the session is gone (419). Null: not a public form, so the usual page. */
    public static function expired(Request $request): ?Response
    {
        if (! self::has($request) || ! $request->hasSession()
            || ($request->route()->getName() === 'employers.apply.store' && ! EnsureEmployerSignupEnabled::enabled())) {
            return null;
        }

        // Refused before the page's own middleware ran, so its security headers are added here.
        return app(SecurityHeaders::class)->handle($request, fn () => self::again($request, self::whyLost($request)));
    }

    public static function again(Request $request, string $why): Response
    {
        $session = $request->session();
        // Not validated yet: only text goes back on the page, never a list.
        $session->now('_old_input', array_filter($request->except(['_token', FormKey::FIELD, self::SHOWN_AGAIN]), is_string(...)));
        $session->now(self::SHOWN_AGAIN, true);
        view()->share('errors', (new ViewErrorBag)->put('default', new MessageBag(['form' => $why])));

        return response(app()->call([app(self::PAGES[$request->route()->getName()]), 'create']), 419);
    }

    private static function whyLost(Request $request): string
    {
        // Only whoever has this very form can ask, and all they learn is that it arrived.
        $sent = $request->input(FormKey::FIELD);
        if (is_string($sent) && FormSubmission::where('key_hash', hash('sha256', $sent))->where('status', FormSubmission::DONE)->exists()) {
            return self::ARRIVED;
        }

        return $request->boolean(self::SHOWN_AGAIN) ? sprintf(self::BLOCKED, config('localgoods.contact_email')) : self::EXPIRED;
    }
}
