<?php

namespace App\Services\Email;

use App\Enums\EmailSendStatus;
use App\Mail\EmployerApplicationDeclinedEmail;
use App\Mail\MerchantApplicationCorrectionEmail;
use App\Mail\MerchantApplicationDecisionEmail;
use App\Models\EmployerApplication;
use App\Models\MerchantApplication;

/**
 * Decision emails to applicants (ADR 0047 step 10; optional, they can
 * unsubscribe). Sent after the decision's transaction committed. They name
 * the decision only: the reason and next step stay on the status page.
 */
class ApplicationEmails
{
    public function __construct(private Outbox $outbox) {}

    public function merchantDecided(MerchantApplication $application): EmailSendStatus
    {
        $application->refresh();
        $approved = $application->status === MerchantApplication::BID_APPROVED;
        if (! $approved && $application->status !== MerchantApplication::DECLINED) {
            return EmailSendStatus::Off;
        }

        return $this->outbox->send(
            new MerchantApplicationDecisionEmail($application->business_name, $approved, route('apply.status')),
            $application->contact_email, null, 'merchant_application:'.$application->id,
        );
    }

    /** The reviewer asked for a correction. What to correct stays on the status page. */
    public function merchantCorrectionAsked(MerchantApplication $application): EmailSendStatus
    {
        return $this->outbox->send(new MerchantApplicationCorrectionEmail(route('apply.status')), $application->contact_email, null, 'merchant_application:'.$application->id);
    }

    public function employerDeclined(EmployerApplication $application): EmailSendStatus
    {
        return $this->outbox->send(
            new EmployerApplicationDeclinedEmail($application->organization_name, route('employers.apply.status')),
            $application->contact_email, null, 'employer_application:'.$application->id,
        );
    }
}
