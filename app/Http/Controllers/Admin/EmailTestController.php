<?php

namespace App\Http\Controllers\Admin;

use App\Enums\EmailSendStatus;
use App\Http\Controllers\Controller;
use App\Mail\TestEmail;
use App\Services\Email\Outbox;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * "Send a test email to me" on the platform admin's Home (ADR 0047 step 10):
 * one email to the signed-in admin's own address, through the same Outbox
 * as every other email, so it proves SES, the From address and the
 * instance role together. Says what happened; never names the address.
 */
class EmailTestController extends Controller
{
    public function __invoke(Request $request, Outbox $outbox): RedirectResponse
    {
        Gate::authorize('send-test-email');
        $user = $request->user();

        $status = $outbox->send(new TestEmail(now('America/New_York')->format('M j, Y g:i A')), $user->email, $user);

        $back = redirect()->to(route('admin.dashboard').'#home-email-heading');

        return $status === EmailSendStatus::Sent
            ? $back->with('status', 'Test email handed to Amazon SES for your address. Check your inbox (and spam) in a minute.')
            : $back->with('error', 'Test email not sent. '.$status->label().'.');
    }
}
