<?php

namespace App\Http\Middleware;

use App\Services\Email\EmailVerification;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The email confirmation gate (ADR 0047 step 10): buying, paying and giving
 * credits, inviting, accepting the employer terms and setting up payouts
 * wait until a new account has confirmed its address. Off when email is off,
 * and never for demo logins, judges, sandbox logins or older accounts
 * (EmailVerification::mustConfirm). Stopping, lowering, revoking and
 * removing never carry it.
 */
class EnsureEmailVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        if (EmailVerification::mustConfirm($request->user())) {
            if ($request->expectsJson()) {
                return response()->json(['message' => EmailVerification::NEEDED], 403);
            }

            return redirect()->back(fallback: route('dashboard'))->with('error', EmailVerification::NEEDED);
        }

        return $next($request);
    }
}
