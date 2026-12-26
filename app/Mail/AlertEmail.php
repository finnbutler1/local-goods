<?php

namespace App\Mail;

use App\Enums\EmailType;

/**
 * An alert to Local Goods itself (ADR 0055): problems that started, problems
 * that are fixed, the daily summary, or a sample. Every line is a fixed
 * sentence with counts and times (AlertWording): never an error's own
 * message, a name, address, amount, Stripe id, key or card detail.
 */
class AlertEmail extends LocalGoodsMail
{
    /** @param  list<array{heading: ?string, lines: list<string>, link: ?string}>  $sections */
    public function __construct(private string $subjectText, public string $intro, public array $sections) {}

    public function type(): EmailType
    {
        return EmailType::Alert;
    }

    protected function subjectLine(): string
    {
        return $this->subjectText;
    }

    protected function viewName(): string
    {
        return 'mail.alert';
    }
}
