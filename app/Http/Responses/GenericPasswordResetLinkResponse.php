<?php

namespace App\Http\Responses;

use App\Support\EmailDelivery;
use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Forgot password?" answers the same way whatever happened (ADR 0047 step
 * 10): an unknown address, a demo login, a judge, a removed login, a link
 * asked for a minute ago and a real send all read alike, so the page never
 * says whether an address has an account.
 */
class GenericPasswordResetLinkResponse implements FailedPasswordResetLinkRequestResponse, SuccessfulPasswordResetLinkRequestResponse
{
    public const SENT = 'If an account uses that address, we\'ve emailed it a link to choose a new password. It works for 30 minutes. Check your spam folder too.';

    public const OFF = 'Contact the admin to reset your password.';

    public function __construct(public string $status = '') {}

    public function toResponse($request): Response
    {
        $message = EmailDelivery::active() ? self::SENT : self::OFF;

        return $request->wantsJson()
            ? new JsonResponse(['message' => $message])
            : back()->with('status', $message);
    }
}
