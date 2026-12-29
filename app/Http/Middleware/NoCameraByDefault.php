<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Around every request: a page SecurityHeaders never reached (a 404, or one
 * refused before it) still can't use the camera (ADR 0059). Without the
 * header a browser would let our own scripts ask for it there. Not on /up,
 * the load balancer's health check, which stays untouched and has no script of ours.
 */
class NoCameraByDefault
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $request->is('up') && ! $response->headers->has('Permissions-Policy') && str_contains((string) $response->headers->get('Content-Type'), 'html')) {
            $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        }

        return $response;
    }
}
