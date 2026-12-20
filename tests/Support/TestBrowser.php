<?php

namespace Tests\Support;

use Closure;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/**
 * One browser with its own cookies, against real database sessions (see
 * Tests\Concerns\RealSessions). Each request starts as PHP does on the live
 * site: nobody signed in, no session loaded, only this browser's cookies.
 * copy() is what a thief with the cookies has.
 */
class TestBrowser
{
    /** @var array<string, string> decrypted, by name */
    public array $cookies = [];

    /** @param Closure(string, string, array<string, mixed>, array<string, string>): TestResponse $send */
    public function __construct(private Closure $send) {}

    public function copy(): self
    {
        return clone $this;
    }

    public function get(string $uri): TestResponse
    {
        return $this->request('GET', $uri);
    }

    /** @param array<string, mixed> $data */
    public function post(string $uri, array $data = []): TestResponse
    {
        return $this->request('POST', $uri, $data);
    }

    /** @param array<string, mixed> $data */
    public function request(string $method, string $uri, array $data = []): TestResponse
    {
        app('session')->forgetDrivers();
        // These keep the session of the request before ("redirect" is where flashed messages go).
        foreach (['session.store', 'auth.driver', 'redirect', ResponseFactory::class] as $name) {
            app()->forgetInstance($name);
            Facade::clearResolvedInstance($name);
        }
        Auth::forgetGuards();
        Cookie::flushQueuedCookies();
        // A route keeps its controller, and Fortify's keep the guard of the request before.
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }

        $response = ($this->send)($method, $uri, $data, $this->cookies);

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getValue() === null || ($cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() < now()->getTimestamp())) {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = $response->getCookie($cookie->getName())->getValue();
            }
        }

        return $response;
    }

    public function isSignedIn(): bool
    {
        return $this->get('/account')->getStatusCode() === 200;
    }
}
