<?php

namespace App\Http\Controllers;

use App\Enums\EmailCategory;
use App\Services\Email\EmailOptOuts;
use App\Support\EmailHash;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * One-click unsubscribe from an optional email (ADR 0047 step 10). The link
 * is signed and carries the category and a keyed hash of the address,
 * never the address. Opening it (GET) only shows a button, so a mail
 * scanner that follows links unsubscribes nobody; the button and a mail
 * app's RFC 8058 one-click POST turn that category off. Works signed in or
 * not, and whether email is on or off.
 */
class EmailUnsubscribeController extends Controller
{
    public function show(Request $request): View
    {
        [$category] = $this->read($request);

        return view('email.unsubscribe', ['category' => $category, 'done' => false, 'action' => $request->fullUrl()]);
    }

    public function store(Request $request): Response
    {
        [$category, $hash] = $this->read($request);
        EmailOptOuts::stopByHash($hash, $category);

        // A mail app's one-click POST gets a plain 200; a person gets the page.
        return $request->has('List-Unsubscribe')
            ? response('Unsubscribed.', 200)
            : response()->view('email.unsubscribe', ['category' => $category, 'done' => true, 'action' => null]);
    }

    /** @return array{0: EmailCategory, 1: string} */
    private function read(Request $request): array
    {
        $category = EmailCategory::tryFrom((string) $request->query('c'));
        $hash = $request->query('e');
        abort_if($category === null || ! EmailHash::looksValid($hash), 404);

        return [$category, $hash];
    }
}
