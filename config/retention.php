<?php

// How long Local Goods keeps things (the /privacy "How long we keep things"
// table reads every number here). The purge commands that enforce them run
// once a day from the scheduler (routes/console.php) and print counts only.
// Contact messages keep their own setting: localgoods.contact_retention_months.
return [

    // address-lookups:purge: address checker and Apply form lookups.
    'address_lookup_days' => 30,

    // applications:purge: deleted this many months after the application's
    // last step (its newest status change, or when it was sent). The application
    // of a shop that joined is kept with the shop instead, then
    // financial_record_years after it left (ADR 0058).
    'application_months' => 12,

    // /privacy and the Apply form promised, until 2026-12-09, that
    // applications are deleted after this date. Every application sent on or
    // before it is deleted once it has passed, whatever the rolling rule says.
    'applications_promised_until' => '2026-12-31',

    // employer-applications:purge (ADR 0047 step 8): declined ones go
    // application_months after the decision, never-decided ones after it was
    // sent; approved ones whose HR admin never set up a sign-in go this many
    // days after the last invite expired. Once an HR admin has signed in, the
    // application is kept with the employer record.
    'employer_application_abandoned_days' => 90,

    // email-sends:purge (ADR 0047 step 10): the send log (kind, sign-in or a
    // scrambled address, time, status; never the address or the body).
    'email_send_days' => 90,

    // feedback:purge: Feedback button entries.
    'feedback_months' => 12,

    // memberships:purge: a removed membership (and the reason given) is deleted
    // this many months after removal, or after financial_record_years if it
    // touched money (App\Services\Memberships\MembershipRetention). Active
    // memberships are kept as long as the account exists.
    'membership_removed_months' => 12,

    // invitations:purge: an invite nobody used is deleted this many days after
    // it expired or was revoked. A used invite is kept while the membership it
    // made exists (it records who invited, and any removal it reversed).
    'invitation_days' => 30,

    // form-submissions:purge (ADR 0052): which forms were sent, so one sent twice
    // is done once. Must stay far longer than FormKey::MAX_AGE_SECONDS (a day).
    'form_submission_days' => 30,

    // sign-in-email-changes:purge (ADR 0061): a request to add or move a sign-in
    // email holds the new address. Never less than the 30 days three wrong answers block.
    'sign_in_email_change_days' => 30,

    // invite-emails:purge (ADR 0061): a work email from an uploaded employee list,
    // kept only until HR sends that person's invite.
    'invite_email_days' => 30,

    // payroll-numbers:purge (ADR 0065): a former employee's payroll number stays until
    // December 31 this many years after the year they left, for that year's W-2s.
    'payroll_number_years_after_leaving' => 1,

    // alerts:purge (ADR 0055): fixed problems and alert emails, a year; never
    // an open problem. Error counts (type, file, line, page name), 90 days.
    'alert_months' => 12,
    'app_error_days' => 90,

    // audit-log:purge (ADR 0056): staff sign-ins, failed tries and downloads.
    // Everything else in the audit log is kept financial_record_years.
    'audit_sign_in_months' => 12,

    // Money records, staff decisions and audit logs are append-only and are
    // not deleted by any command. Stated keep period on /privacy.
    'financial_record_years' => 7,

    // reviewers:retire --anonymize refuses before this date (DC time):
    // judging ended 2026-11-30, and this leaves two months for follow-up.
    'reviewers_anonymize_after' => '2027-01-31',
];
