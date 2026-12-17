<?php

namespace App\Mail;

use App\Enums\EmailType;

/** "Send a test email to me" on the platform admin's Home (ADR 0047 step 10). */
class TestEmail extends LocalGoodsMail
{
    public function __construct(public string $sentAt) {}

    public function type(): EmailType
    {
        return EmailType::Test;
    }

    protected function subjectLine(): string
    {
        return 'Local Goods test email';
    }

    protected function viewName(): string
    {
        return 'mail.test';
    }
}
