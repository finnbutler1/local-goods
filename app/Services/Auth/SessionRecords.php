<?php

namespace App\Services\Auth;

use App\Services\Sandbox\Sandbox;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\Auth;

/**
 * The `database` session driver (ADR 0049; registered in AppServiceProvider):
 * Laravel's own, with two differences.
 *
 * - No IP address or browser string is stored: nothing uses them.
 * - user_id is only ever a live login's id. Sandbox sessions are kept in the
 *   same table, but their logins live in the sandbox's own file, where the
 *   ids overlap the live ones: "end every session of user 5" must never
 *   reach sandbox user 5, so their rows carry no user id.
 */
class SessionRecords extends DatabaseSessionHandler
{
    protected function userId()
    {
        // UseSandbox makes the sandbox guard the default on every sandbox page, with or without a live sandbox.
        return Auth::getDefaultDriver() === Sandbox::GUARD ? null : Auth::guard('web')->id();
    }

    protected function addRequestInformation(&$payload)
    {
        return $this;
    }
}
