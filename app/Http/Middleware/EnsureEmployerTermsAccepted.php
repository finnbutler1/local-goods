<?php

namespace App\Http\Middleware;

use App\Services\Employers\EmployerTerms;
use App\Support\CurrentOrganization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The employer terms gate (ADR 0047 step 8) on every employer route that
 * adds to the program: buying, paying, giving, inviting, adding to the
 * roster. Until an HR admin accepts the current terms, the request is
 * refused before anything changes, with a plain message pointing at the
 * terms step. Routes that stop, lower or exit (cancel, revoke, remove,
 * refund requests) never carry it; the program form is checked in its
 * controller, where lowering is always allowed (EmployerTerms::raises).
 */
class EnsureEmployerTermsAccepted
{
    public function handle(Request $request, Closure $next): Response
    {
        $employer = app(CurrentOrganization::class)->employer($request->user());
        if ($employer !== null && EmployerTerms::pending($employer)) {
            $message = EmployerTerms::message($employer);
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 403);
            }

            return redirect()->to(route('employer.dashboard').'#terms')->with('error', $message);
        }

        return $next($request);
    }
}
