<?php

namespace App\Http\Middleware;

use App\Support\OldWalletLinks;
use App\Support\PrivatePages;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

/**
 * Laravel's session start, less one thing (ADR 0066): on an employee's or
 * resident's own pages, the "previous page" it keeps never says which shop or
 * search, and neither does the page to open after signing in. Bound in place
 * of StartSession in AppServiceProvider.
 */
class PrivateStartSession extends StartSession
{
    protected function storeCurrentUrl(Request $request, $session)
    {
        if (! PrivatePages::is($request)) {
            parent::storeCurrentUrl($request, $session);

            return;
        }
        if ($request->isMethod('GET') && $request->user() === null && $session->get('url.intended') === $request->fullUrl()) {
            $session->put('url.intended', OldWalletLinks::throughSignIn($request)[0]);
        }
        // A page that only answers a script isn't one to go back to.
        if ($request->isMethod('GET') && ! $request->expectsJson()) {
            $session->setPreviousUrl(PrivatePages::plain($request->fullUrl()));
            $session->setPreviousRoute(null);
        }
    }
}
