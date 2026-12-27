<?php

namespace App\Http\Middleware;

use App\Enums\AuditAction;
use App\Services\Audit\AuditLog;
use App\Services\Auth\UserSessions;
use App\Support\StaffTimeout;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs staff out after 30 minutes without activity or 12 hours after signing
 * in (App\Support\StaffTimeout, ADR 0056), whether or not the page's own timer
 * ran. A form sent too late changes nothing, and the login page says so.
 *
 * Opening a page or sending a form is activity. What a page asks for in the
 * background (a GET that wants JSON) is not. While someone types or scrolls,
 * the page says so itself (staff-session.stay, resources/js/staff-session.js).
 */
class EndStaffSessions
{
    /** Asked by the page's own timer; answered with "signed out" instead of an error. */
    public const STATUS_ROUTE = 'staff-session.show';

    public const NOT_KEPT = 'Please log in again. Staff accounts can\'t stay logged in on a device.';

    public function __construct(private StaffTimeout $timeout, private UserSessions $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->timeout->appliesTo($request->user())) {
            return $next($request);
        }
        // "Keep me logged in" would start a new 12 hours by itself.
        $ended = Auth::guard('web')->viaRemember() ? self::NOT_KEPT : null;
        if ($ended === null) {
            StaffTimeout::startIfNew($request->session());
            $by = StaffTimeout::endedBy($request->session());
            if ($by !== null) {
                $ended = StaffTimeout::message($by);
                AuditLog::record(AuditAction::SignedOut, $request->user(), $request->user(), ['how' => $by === StaffTimeout::MAX ? '12-hour-limit' : 'no-activity']);
            }
        }

        if ($ended !== null) {
            $this->sessions->endThis($request);
            if ($request->routeIs(self::STATUS_ROUTE)) {
                return $next($request);
            }
            $message = $ended.($request->isMethodSafe() ? '' : ' '.RequireTwoStepSignIn::NOTHING_SENT);

            return $request->expectsJson() ? response()->json(['message' => $message], 401) : redirect()->guest(route('login'))->with('notice', $message);
        }

        if (! $request->isMethodSafe() || ! ($request->expectsJson() || $request->routeIs(self::STATUS_ROUTE))) {
            StaffTimeout::touch($request->session());
        }

        return $next($request);
    }
}
