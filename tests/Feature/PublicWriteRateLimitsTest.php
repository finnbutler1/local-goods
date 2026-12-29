<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * No one can flood a form that works without signing in (ADR 0050, item 11).
 *
 * Every route that accepts a write (POST, PUT, PATCH, DELETE) and doesn't
 * need a login must carry a rate limit: either throttle:N,M,<its own name>
 * (its own counter) or one of the named limiters below, whose limits
 * RateLimitsTest proves. The route list is read live, so a public form added
 * later fails here until it has one. Then each numbered limit is proved by
 * sending one request too many.
 */
class PublicWriteRateLimitsTest extends TestCase
{
    use RefreshDatabase;

    /** Named limiters (AppServiceProvider, FortifyServiceProvider), each proved in RateLimitsTest. */
    private const NAMED_LIMITERS = ['auth-forms', 'login', 'two-factor'];

    /** Public write routes with no limit, and why that is safe. */
    private const NO_LIMIT_NEEDED = [
        // Route::redirect to /login for any method: it reads nothing and writes nothing.
        'demo/{any?}' => 'redirect only',
    ];

    /** The public forms named in the security check, which must stay on the list. */
    private const MUST_BE_COVERED = [
        'login', 'forgot-password', 'reset-password', 'two-factor-challenge', 'apply', 'apply/status', 'employers/apply',
        'employers/apply/status', 'contact', 'invite', 'invite/accept', 'password/new', 'email/unsubscribe', 'judge-access',
    ];

    public function test_every_public_write_route_has_a_rate_limit(): void
    {
        $missing = [];
        $covered = [];

        foreach ($this->publicWriteRoutes() as $route) {
            if (array_key_exists($route->uri(), self::NO_LIMIT_NEEDED)) {
                continue;
            }
            $limits = $this->throttles($route);
            $own = array_filter($limits, fn (array $l) => count($l) === 3 && ctype_digit($l[0]) && ctype_digit($l[1]) && $l[2] !== '');
            $named = array_filter($limits, fn (array $l) => count($l) === 1 && in_array($l[0], self::NAMED_LIMITERS, true));

            if ($own === [] && $named === []) {
                $missing[] = implode('|', $route->methods()).' /'.$route->uri();
            }
            $covered[] = $route->uri();
        }

        $this->assertSame([], $missing, 'Give each a throttle:N,M,<route name> (its own counter).');
        foreach (self::MUST_BE_COVERED as $uri) {
            $this->assertContains($uri, $covered, "/{$uri} is no longer a public write route: update this list.");
        }
    }

    public function test_the_verification_resend_is_limited_too(): void
    {
        $route = Route::getRoutes()->getByName('verification.send');

        $this->assertContains(['3', '10', 'verification.send'], $this->throttles($route));
    }

    public function test_each_numbered_limit_refuses_one_request_too_many(): void
    {
        config(['employer_signup.enabled' => true]);
        $proved = 0;

        foreach ($this->publicWriteRoutes() as $route) {
            // Sandbox routes need a sandbox; their limits are read above and run in the sandbox tests.
            if (str_starts_with($route->uri(), 'sandbox/') || array_key_exists($route->uri(), self::NO_LIMIT_NEEDED)) {
                continue;
            }
            foreach ($this->throttles($route) as $limit) {
                if (count($limit) !== 3 || ! ctype_digit($limit[0])) {
                    continue;
                }
                $method = array_values(array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']))[0];
                $uri = '/'.str_replace(['{application}', '{hash}'], ['1', 'x'], $route->uri());

                for ($i = 1; $i <= (int) $limit[0]; $i++) {
                    $status = $this->call($method, $uri)->getStatusCode();
                    $this->assertNotSame(429, $status, "{$method} {$uri}: request {$i} of {$limit[0]} was refused.");
                }
                $this->call($method, $uri)->assertStatus(429);
                $proved++;
            }
        }

        $this->assertGreaterThanOrEqual(10, $proved);
    }

    /** @return list<RoutingRoute> */
    private function publicWriteRoutes(): array
    {
        return array_values(array_filter(Route::getRoutes()->getRoutes(), function (RoutingRoute $route) {
            $writes = array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== [];
            $middleware = $route->gatherMiddleware();
            $needsLogin = (bool) array_filter($middleware, fn ($m) => is_string($m) && ($m === 'auth' || str_starts_with($m, 'auth:')));

            return $writes && ! $needsLogin;
        }));
    }

    /** @return list<list<string>> each throttle's arguments */
    private function throttles(RoutingRoute $route): array
    {
        $found = [];
        foreach ($route->gatherMiddleware() as $m) {
            if (is_string($m) && str_starts_with($m, 'throttle:')) {
                $found[] = explode(',', substr($m, 9));
            }
        }

        return $found;
    }
}
