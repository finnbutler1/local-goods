<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Mail;

/**
 * Email on (ADR 0047 step 10) without ever sending: the mailer setting says
 * "ses", so EmailDelivery::active() is true, and Mail::fake() keeps every
 * message in memory. No test talks to Amazon SES.
 */
trait SendsEmail
{
    protected function emailOn(): void
    {
        Mail::fake();
        config(['mail.default' => 'ses']);
    }

    protected function emailOff(string $mailer = 'log'): void
    {
        Mail::fake();
        config(['mail.default' => $mailer]);
    }
}
