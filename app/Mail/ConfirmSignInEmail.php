<?php

namespace App\Mail;

use App\Enums\EmailType;
use App\Models\SignInEmailChange;

/** To the new address: the link that confirms it (ADR 0061; essential). */
class ConfirmSignInEmail extends LocalGoodsMail
{
    public function __construct(public string $link, public string $kind) {}

    public function type(): EmailType
    {
        return EmailType::ConfirmSignInEmail;
    }

    protected function subjectLine(): string
    {
        return $this->kind === SignInEmailChange::PERSONAL ? 'Confirm your personal email' : 'Move your Local Goods sign-in';
    }

    protected function viewName(): string
    {
        return 'mail.confirm-sign-in-email';
    }
}
