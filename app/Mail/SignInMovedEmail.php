<?php

namespace App\Mail;

use App\Enums\EmailType;

/** To the new address, once Local Goods moved the sign-in there (ADR 0061; essential). */
class SignInMovedEmail extends LocalGoodsMail
{
    public function type(): EmailType
    {
        return EmailType::SignInMoved;
    }

    protected function subjectLine(): string
    {
        return 'Your Local Goods sign-in has moved here';
    }

    protected function viewName(): string
    {
        return 'mail.sign-in-moved';
    }
}
