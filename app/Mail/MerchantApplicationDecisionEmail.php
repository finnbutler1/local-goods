<?php

namespace App\Mail;

use App\Enums\EmailType;

/**
 * A district approved or declined a shop's application (ADR 0047 step 10;
 * optional, "application_updates"). No reason and no status token: the
 * applicant reads the decision on the status page from the link they saved.
 */
class MerchantApplicationDecisionEmail extends LocalGoodsMail
{
    public function __construct(public string $businessName, public bool $approved, public string $statusPage) {}

    public function type(): EmailType
    {
        return EmailType::MerchantApplicationDecision;
    }

    protected function subjectLine(): string
    {
        return 'A decision on your Local Goods application: '.$this->businessName;
    }

    protected function viewName(): string
    {
        return 'mail.merchant-application-decision';
    }
}
