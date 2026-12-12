<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Employer self sign-up is off unless EMPLOYER_SIGNUP_ENABLED is exactly
 * true (ADR 0047 step 8). Off, every /employers/apply page answers 404,
 * as if it didn't exist.
 */
class EnsureEmployerSignupEnabled
{
    public static function enabled(): bool
    {
        return config('employer_signup.enabled') === true;
    }

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::enabled(), 404);

        return $next($request);
    }
}
