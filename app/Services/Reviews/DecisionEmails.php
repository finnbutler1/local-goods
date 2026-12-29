<?php

namespace App\Services\Reviews;

use App\Mail\PaymentDecidedEmail;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Email\EmailVerification;
use App\Services\Email\Outbox;

/**
 * The optional email to the employee and the shop when a payment that waited
 * is decided (ADR 0059). Called once, after the decision is saved. A failed
 * email never undoes or hides the decision. Outbox skips demo logins, judges,
 * removed logins and anyone who turned it off.
 */
class DecisionEmails
{
    public function __construct(private Outbox $outbox) {}

    public function decided(Redemption $payment): void
    {
        rescue(function () use ($payment) {
            $day = $payment->created_at->setTimezone('America/New_York')->format('M j');
            $this->send($payment, User::find($payment->employee?->user_id), new PaymentDecidedEmail($day, false, route('employee.wallet')));
            $this->send($payment, User::find($payment->merchant?->user_id), new PaymentDecidedEmail($day, true, route('merchant.dashboard')));
        });
    }

    private function send(Redemption $payment, ?User $to, PaymentDecidedEmail $mail): void
    {
        // An address nobody confirmed may be a stranger's.
        if ($to !== null && ! EmailVerification::mustConfirm($to)) {
            $this->outbox->send($mail, $to->email, $to, "redemption:{$payment->id}");
        }
    }
}
