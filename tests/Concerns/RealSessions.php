<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Auth;
use Tests\Support\TestBrowser;

/** Database sessions as on the live site (.ebextensions/laravel.config), and browsers that each keep their own cookies. */
trait RealSessions
{
    protected function useRealSessions(): void
    {
        config(['session.driver' => 'database', 'session.encrypt' => true, 'session.lottery' => [0, 100]]);
    }

    protected function browser(): TestBrowser
    {
        return new TestBrowser(function (string $method, string $uri, array $data, array $cookies) {
            $this->defaultCookies = [];
            $response = $this->withCookies($cookies)->call($method, $uri, $data, $this->prepareCookiesForRequest());
            $this->defaultCookies = [];

            return $response;
        });
    }

    /** A browser that logged in with the password, with "Keep me signed in" or not. */
    protected function browserFor(string $email, string $password, bool $remember = false): TestBrowser
    {
        $browser = $this->browser();
        $browser->post('/login', ['email' => $email, 'password' => $password] + ($remember ? ['remember' => '1'] : []))->assertRedirect();

        return $browser;
    }

    /** The same browser's "Keep me signed in" cookie alone, as if its session had expired. */
    protected function rememberCookieOnly(TestBrowser $browser): TestBrowser
    {
        $name = Auth::guard('web')->getRecallerName();
        $only = $browser->copy();
        $only->cookies = array_intersect_key($browser->cookies, [$name => true]);
        $this->assertNotSame([], $only->cookies, 'That browser has no "Keep me signed in" cookie.');

        return $only;
    }
}
