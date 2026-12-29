<?php

namespace App\Mail;

use App\Enums\EmailType;

/**
 * Payments are waiting for a decision (ADR 0059), to the people who make it:
 * how many in one district, the longest wait, and a link. No person, shop,
 * amount or reason.
 */
class ReviewReminderEmail extends LocalGoodsMail
{
    public function __construct(public int $count, public string $longest, public string $district, public string $url) {}

    public function type(): EmailType
    {
        return EmailType::ReviewReminder;
    }

    protected function subjectLine(): string
    {
        return $this->count === 1 ? 'A payment is waiting for a decision' : $this->count.' payments are waiting for a decision';
    }

    protected function viewName(): string
    {
        return 'mail.review-reminder';
    }
}
