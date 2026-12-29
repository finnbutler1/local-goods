<?php

namespace App\Mail;

use App\Enums\EmailType;

/**
 * Confirm the email address on a merchant application (ADR 0058; essential).
 * Anyone can type any address into the form, so it repeats nothing they typed.
 */
class ConfirmApplicationEmail extends LocalGoodsMail
{
    public function __construct(public string $link, public int $days) {}

    public function type(): EmailType
    {
        return EmailType::ConfirmApplicationEmail;
    }

    protected function subjectLine(): string
    {
        return 'Confirm the email on your Local Goods application';
    }

    protected function viewName(): string
    {
        return 'mail.confirm-application-email';
    }
}
