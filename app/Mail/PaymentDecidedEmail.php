<?php

namespace App\Mail;

use App\Enums\EmailType;

/**
 * A payment that waited for a person was decided (ADR 0059; optional,
 * "payment_updates"). It may go to a work inbox, so it names no shop, amount,
 * outcome or reason: only the day of the payment and where to look.
 */
class PaymentDecidedEmail extends LocalGoodsMail
{
    /** @param  string  $day  "Dec 29", DC time */
    public function __construct(public string $day, public bool $forShop, public string $url) {}

    public function type(): EmailType
    {
        return EmailType::PaymentDecided;
    }

    protected function subjectLine(): string
    {
        return 'A payment has been decided';
    }

    protected function viewName(): string
    {
        return 'mail.payment-decided';
    }
}
