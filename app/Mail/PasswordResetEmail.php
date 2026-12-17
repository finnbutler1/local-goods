<?php

namespace App\Mail;

use App\Enums\EmailType;

/**
 * A password reset link (ADR 0047 step 10; essential). The token travels
 * after # (/password/new#<token>), so it never reaches a server log.
 */
class PasswordResetEmail extends LocalGoodsMail
{
    public function __construct(public string $link, public int $minutes) {}

    public function type(): EmailType
    {
        return EmailType::PasswordReset;
    }

    protected function subjectLine(): string
    {
        return 'Choose a new Local Goods password';
    }

    protected function viewName(): string
    {
        return 'mail.password-reset';
    }
}
