<?php

namespace App\Mail;

use App\Enums\EmailType;

/** To an address someone typed that already has an account: the page they typed it on never says so (ADR 0061; essential). */
class AddressInUseEmail extends LocalGoodsMail
{
    public bool $links = false;

    public function type(): EmailType
    {
        return EmailType::AddressInUse;
    }

    protected function subjectLine(): string
    {
        return 'Your address was typed on Local Goods';
    }

    protected function viewName(): string
    {
        return 'mail.address-in-use';
    }
}
