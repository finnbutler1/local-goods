<?php

namespace App\Mail;

use App\Enums\EmailType;

/**
 * HR marked this person as left (ADR 0061; essential). It may be read by
 * their old employer, so it has no link, and never says whether they have
 * credits left or another address. $canReset (a building only): password
 * links still go to an address of theirs.
 */
class LeftEmployerEmail extends LocalGoodsMail
{
    public bool $links = false;

    public function __construct(public string $employerName, public bool $building = false, public bool $canReset = false) {}

    public function type(): EmailType
    {
        return EmailType::LeftEmployer;
    }

    protected function subjectLine(): string
    {
        return 'Your Local Goods wallet is still yours';
    }

    protected function viewName(): string
    {
        return 'mail.left-employer';
    }
}
