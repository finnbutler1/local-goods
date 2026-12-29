<?php

namespace App\Mail;

use App\Enums\EmailType;

/** The reviewer asked a shop to correct its application (ADR 0058; optional, "application_updates"). What to correct is on the status page. */
class MerchantApplicationCorrectionEmail extends LocalGoodsMail
{
    public function __construct(public string $statusPage) {}

    public function type(): EmailType
    {
        return EmailType::MerchantApplicationCorrection;
    }

    protected function subjectLine(): string
    {
        return 'Your Local Goods application needs a correction';
    }

    protected function viewName(): string
    {
        return 'mail.merchant-application-correction';
    }
}
