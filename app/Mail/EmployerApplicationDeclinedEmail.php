<?php

namespace App\Mail;

use App\Enums\EmailType;

/**
 * A district declined an employer's application (ADR 0047 step 10;
 * optional, "application_updates"). An approval needs no email of its own:
 * it sends the HR admin invite. No reason and no token: the status page has
 * them.
 */
class EmployerApplicationDeclinedEmail extends LocalGoodsMail
{
    public function __construct(public string $organizationName, public string $statusPage) {}

    public function type(): EmailType
    {
        return EmailType::EmployerApplicationDeclined;
    }

    protected function subjectLine(): string
    {
        return 'A decision on your Local Goods application: '.$this->organizationName;
    }

    protected function viewName(): string
    {
        return 'mail.employer-application-declined';
    }
}
