<?php

namespace App\Http\Middleware;

use App\Support\PrivatePages;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser security headers on web responses. Added to the "web" group only, so
 * /stripe/webhook (api group) and /up (health check) are untouched.
 *
 * The Content-Security-Policy is enforced (ADR 0050 addendum): scripts run
 * only from our own origin, Stripe, or an inline <script> carrying this
 * response's nonce (a fresh random value per request; Vite's tags and the
 * theme script in components/brand-head use it). Inline event handlers
 * (onclick="" …) never run, and styles come only from our own files, never
 * from a style="" attribute or a <style> tag without the nonce (ADR 0057;
 * a script changing element.style still works). Two switches in Beanstalk:
 * CSP_STRICT_STYLES=false allows inline styles again and only reports them;
 * CSP_ENFORCE=false sends the whole policy report-only instead.
 */
class SecurityHeaders
{
    // Stripe's security guide (read 2026-12-21): Stripe.js and Checkout.
    public const STRIPE_SCRIPTS = ['https://js.stripe.com', 'https://*.js.stripe.com', 'https://checkout.stripe.com'];

    public const STRIPE_CONNECT = ['https://api.stripe.com', 'https://checkout.stripe.com', 'https://m.stripe.network', 'https://r.stripe.com'];

    public const STRIPE_FRAMES = ['https://js.stripe.com', 'https://*.js.stripe.com', 'https://hooks.stripe.com', 'https://checkout.stripe.com'];

    public function handle(Request $request, Closure $next): Response
    {
        // A fresh nonce for this response, before any view renders.
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // An employee's or resident's page never says where the next request comes from: not to us, not to Google Maps (ADR 0066).
        $response->headers->set('Referrer-Policy', PrivatePages::is($request) ? 'no-referrer' : 'strict-origin-when-cross-origin');
        $response->headers->set('X-Frame-Options', 'DENY');
        // "payment" is left alone: Stripe's embedded Checkout uses it.
        // Only the counter page may ask for the camera, to scan a pay code (ADR 0059).
        $camera = $request->routeIs('merchant.counter') && $response->getStatusCode() === 200 ? 'camera=(self)' : 'camera=()';
        $response->headers->set('Permissions-Policy', $camera.', microphone=(), geolocation=()');
        $strict = (bool) config('security.csp_strict_styles');
        if (config('security.csp_enforce')) {
            $response->headers->set('Content-Security-Policy', $this->policy($nonce, $request->isSecure(), $strict));
        }
        if (! config('security.csp_enforce') || ! $strict) {
            $response->headers->set('Content-Security-Policy-Report-Only', $this->policy($nonce, false, strictStyles: true));
        }

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    /**
     * $upgrade adds upgrade-insecure-requests (HTTPS only: on a local http
     * address it would send every request to https). $strictStyles leaves
     * 'unsafe-inline' out of style-src.
     */
    public function policy(string $nonce, bool $upgrade = false, bool $strictStyles = false): string
    {
        $dev = $this->viteDevOrigins();

        return implode('; ', array_filter([
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}' ".implode(' ', self::STRIPE_SCRIPTS).$dev,
            "style-src 'self'".($strictStyles ? " 'nonce-{$nonce}'" : " 'unsafe-inline'").$dev,
            "img-src 'self' data: https://*.stripe.com",
            "font-src 'self' data:".$dev,
            "connect-src 'self' ".implode(' ', self::STRIPE_CONNECT).$dev,
            'frame-src '.implode(' ', self::STRIPE_FRAMES),
            "frame-ancestors 'none'",
            "base-uri 'self'",
            // A sandbox's Buy credits redirects to Stripe's hosted Checkout (ADR 0045 addendum).
            "form-action 'self' https://checkout.stripe.com",
            "object-src 'none'",
            $upgrade ? 'upgrade-insecure-requests' : null,
        ]));
    }

    /** Vite's dev server (only while public/hot exists, i.e. locally). */
    private function viteDevOrigins(): string
    {
        $hot = public_path('hot');
        if (! is_file($hot)) {
            return '';
        }
        $origin = rtrim(trim((string) file_get_contents($hot)), '/');

        return $origin === '' ? '' : ' '.$origin.' '.str_replace('http', 'ws', $origin);
    }
}
