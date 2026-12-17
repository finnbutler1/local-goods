<?php

namespace App\Mail;

use App\Enums\EmailType;

/**
 * The platform admin's reply to a Contact page message (ADR 0047 step 10;
 * essential: they wrote to us). Replies go to hello@ (Reply-To). Their
 * original message is not quoted back.
 */
class ContactReplyEmail extends LocalGoodsMail
{
    public function __construct(public string $name, public string $body, public string $wroteOn) {}

    public function type(): EmailType
    {
        return EmailType::ContactReply;
    }

    protected function subjectLine(): string
    {
        return 'Re: your message to Local Goods';
    }

    protected function viewName(): string
    {
        return 'mail.contact-reply';
    }
}
