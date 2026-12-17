<?php

namespace App\Http\Controllers;

use App\Enums\EmailSendStatus;
use App\Models\User;
use App\Services\Email\EmailVerification;
use App\Support\EmailDelivery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Confirming an email address (ADR 0047 step 10). The emailed link is
 * signed, lasts an hour and needs the login it names to be signed in. With
 * email off both routes are a 404.
 */
class EmailVerificationController extends Controller
{
    public function verify(Request $request, int $id, string $hash): RedirectResponse
    {
        abort_unless(EmailDelivery::active(), 404);
        $user = $request->user();
        if (! $user instanceof User || $user->id !== $id) {
            return redirect()->route('dashboard')->with('error', 'That link is for a different account. Sign in as the account it was sent to, then open it again.');
        }
        if (! EmailVerification::confirm($user, $hash)) {
            return redirect()->route('dashboard')->with('error', 'That link is for an older email address. Send a new one from the banner.');
        }

        return redirect()->route('dashboard')->with('status', 'Thanks: your email address is confirmed.');
    }

    public function resend(Request $request, EmailVerification $verification): RedirectResponse
    {
        abort_unless(EmailDelivery::active(), 404);
        $user = $request->user();
        if (! EmailVerification::mustConfirm($user)) {
            return redirect()->back(fallback: route('dashboard'))->with('status', 'Your email address is already confirmed.');
        }

        $status = $verification->send($user);

        return redirect()->back(fallback: route('dashboard'))->with(...$status === EmailSendStatus::Sent
            ? ['status', 'We sent a new link to '.EmailVerification::masked($user->email).'. It works for '.EmailVerification::LINK_MINUTES.' minutes.']
            : ['error', 'We couldn\'t send the email just now. Try again in a few minutes.']);
    }
}
