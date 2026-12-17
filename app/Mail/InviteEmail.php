<?php

namespace App\Mail;

use App\Enums\EmailType;

/**
 * An invite link (ADR 0047 step 10; essential, no opt-out). The link carries
 * the proof only this email has, so accepting from it confirms the address.
 * The same link without the proof is shown to the inviter to copy.
 */
class InviteEmail extends LocalGoodsMail
{
    public function __construct(
        public string $organizationName,
        public string $roleLabel,
        public string $link,
        public string $until,
    ) {}

    public function type(): EmailType
    {
        return EmailType::Invite;
    }

    protected function subjectLine(): string
    {
        return 'Your invite to Local Goods: '.$this->organizationName;
    }

    protected function viewName(): string
    {
        return 'mail.invite';
    }
}
