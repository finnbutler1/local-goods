<?php

namespace App\Mail;

use App\Enums\EmailType;

/** Confirm your email address (ADR 0047 step 10; essential). */
class VerifyEmail extends LocalGoodsMail
{
    public function __construct(public string $link, public int $minutes) {}

    public function type(): EmailType
    {
        return EmailType::VerifyEmail;
    }

    protected function subjectLine(): string
    {
        return 'Confirm your email address';
    }

    protected function viewName(): string
    {
        return 'mail.verify-email';
    }
}
