<?php

namespace App\Mail;

use App\Enums\EmailType;

/** The employer terms changed; an HR admin accepts them again (ADR 0047 step 10; optional, "terms_updates"). */
class EmployerTermsChangedEmail extends LocalGoodsMail
{
    public function __construct(public string $organizationName, public string $termsDate, public string $dashboard) {}

    public function type(): EmailType
    {
        return EmailType::EmployerTermsChanged;
    }

    protected function subjectLine(): string
    {
        return 'The Local Goods employer terms have changed';
    }

    protected function viewName(): string
    {
        return 'mail.employer-terms-changed';
    }
}
