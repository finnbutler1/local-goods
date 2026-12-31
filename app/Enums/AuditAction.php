<?php

namespace App\Enums;

/**
 * Everything the admin audit log records (ADR 0056): what it is called, how
 * long it is kept, and the only details it may carry. A detail is a number,
 * yes/no, a date or a short code word, never typed text.
 */
enum AuditAction: string
{
    // Money
    case PaymentApproved = 'payment_approved';
    case PaymentDenied = 'payment_denied';
    case PaymentCancelled = 'payment_cancelled';
    case CorrectionApproved = 'correction_approved';
    case CorrectionRejected = 'correction_rejected';
    case CorrectionRetried = 'correction_retried';
    case CorrectionClosed = 'correction_closed';
    case MoneySwept = 'money_swept';
    case ShortfallSettled = 'shortfall_settled';
    case PaidAgain = 'paid_again';
    case RecordedFromStripe = 'recorded_from_stripe';
    case OwedTransfersRetried = 'owed_transfers_retried';
    case CreditsBought = 'credits_bought';
    case PurchasePaymentStarted = 'purchase_payment_started';
    case PurchaseCancelled = 'purchase_cancelled';
    case CreditsGiven = 'credits_given';
    case PayrollCorrected = 'payroll_corrected';
    case ProgramFeeRequested = 'program_fee_requested';
    case ProgramFeeNoted = 'program_fee_noted';

    // Settings
    case PaymentLimitsChanged = 'payment_limits_changed';
    case MerchantFeeChanged = 'merchant_fee_changed';
    case EmployerProgramChanged = 'employer_program_changed';
    case PayrollRatesChanged = 'payroll_rates_changed';
    case PartnershipChanged = 'partnership_changed';
    case DistrictProgramChanged = 'district_program_changed';
    case DistrictSignupChanged = 'district_signup_changed';
    case ApplicationApproved = 'application_approved';
    case ApplicationDeclined = 'application_declined';
    case ShopConfirmed = 'shop_confirmed';
    case ShopCheckNoted = 'shop_check_noted';
    case ShopSuspended = 'shop_suspended';
    case ShopReopened = 'shop_reopened';
    case PayoutsPaused = 'payouts_paused';
    case PayoutsResumed = 'payouts_resumed';
    case ShopClosed = 'shop_closed';
    case ShopChangeApproved = 'shop_change_approved';
    case ShopChangeDeclined = 'shop_change_declined';
    case EligibilityDecided = 'eligibility_decided';
    case DemoMerchantsConnected = 'demo_merchants_connected';
    case OperatingAccountCreated = 'operating_account_created';

    // Access
    case InviteMade = 'invite_made';
    case InviteRevoked = 'invite_revoked';
    case InviteUsed = 'invite_used';
    case AccessRemoved = 'access_removed';
    case EmployeeLeavingChanged = 'employee_leaving_changed';
    case SignInMove = 'sign_in_move';
    case EmployeeGroupChanged = 'employee_group_changed';
    case PayrollNumberChanged = 'payroll_number_changed';
    case JudgeLinkMade = 'judge_link_made';
    case JudgeLinkRevoked = 'judge_link_revoked';
    case PlatformAdminAdded = 'platform_admin_added';
    case PlatformAdminEmailMoved = 'platform_admin_email_moved';

    // Passwords and two-step sign-in
    case PasswordChanged = 'password_changed';
    case OtherDevicesSignedOut = 'other_devices_signed_out';
    case SignInEmailChanged = 'sign_in_email_changed';
    case TwoStepOn = 'two_step_on';
    case TwoStepOff = 'two_step_off';
    case RecoveryCodesMade = 'recovery_codes_made';
    case RecoveryCodeUsed = 'recovery_code_used';

    // Signing in
    case SignedIn = 'signed_in';
    case SignedOut = 'signed_out';
    case SignInFailed = 'sign_in_failed';

    // Downloads
    case Downloaded = 'downloaded';

    public const GROUPS = ['money' => 'Money', 'settings' => 'Settings', 'access' => 'Access', 'security' => 'Passwords and two-step sign-in', 'sign-in' => 'Signing in', 'downloads' => 'Downloads'];

    public function label(): string
    {
        return match ($this) {
            self::PaymentApproved => 'Approved a held payment',
            self::PaymentDenied => 'Denied a held payment',
            self::PaymentCancelled => 'Cancelled a held payment',
            self::CorrectionApproved => 'Approved a correction',
            self::CorrectionRejected => 'Rejected a correction',
            self::CorrectionRetried => 'Retried a correction',
            self::CorrectionClosed => 'Closed a failed correction',
            self::MoneySwept => 'Swept money to Local Goods Operating',
            self::ShortfallSettled => 'Settled a shortfall',
            self::PaidAgain => 'Paid a merchant again',
            self::RecordedFromStripe => 'Recorded a change from Stripe',
            self::OwedTransfersRetried => 'Retried owed transfers',
            self::CreditsBought => 'Asked to buy credits',
            self::PurchasePaymentStarted => 'Started paying for a purchase again',
            self::PurchaseCancelled => 'Cancelled a purchase',
            self::CreditsGiven => 'Gave credits',
            self::PayrollCorrected => 'Recorded a payroll correction',
            self::ProgramFeeRequested => 'Started paying the BID program fee',
            self::ProgramFeeNoted => 'Wrote a note on a program fee',
            self::PaymentLimitsChanged => 'Changed the payment limits',
            self::MerchantFeeChanged => 'Changed the merchant fee',
            self::EmployerProgramChanged => 'Changed the employer\'s program amounts',
            self::PayrollRatesChanged => 'Changed the employer\'s own payroll tax rates',
            self::PartnershipChanged => 'Changed a BID partnership',
            self::DistrictProgramChanged => 'Changed a district\'s program details',
            self::DistrictSignupChanged => 'Opened or closed a district\'s sign-up',
            self::ApplicationApproved => 'Approved an application',
            self::ApplicationDeclined => 'Declined an application',
            self::ShopConfirmed => 'Confirmed a shop',
            self::ShopCheckNoted => 'Told a shop what its check is missing',
            self::ShopSuspended => 'Suspended a shop',
            self::ShopReopened => 'Opened a suspended shop again',
            self::PayoutsPaused => 'Paused payouts to a shop',
            self::PayoutsResumed => 'Started payouts to a shop again',
            self::ShopClosed => 'Closed a shop',
            self::ShopChangeApproved => 'Approved a shop\'s new name or address',
            self::ShopChangeDeclined => 'Didn\'t approve a shop\'s new name or address',
            self::EligibilityDecided => 'Decided on a merchant candidate',
            self::DemoMerchantsConnected => 'Connected demo merchants to Stripe',
            self::OperatingAccountCreated => 'Set up Local Goods Operating in Stripe',
            self::InviteMade => 'Made an invite',
            self::InviteRevoked => 'Revoked an invite',
            self::InviteUsed => 'Used an invite',
            self::AccessRemoved => 'Removed someone\'s access',
            self::EmployeeLeavingChanged => 'Marked an employee as left or back',
            self::SignInMove => 'Worked on moving someone\'s sign-in',
            self::EmployeeGroupChanged => 'Changed an employer\'s groups',
            self::PayrollNumberChanged => 'Changed an employee\'s payroll number',
            self::JudgeLinkMade => 'Made a judge link',
            self::JudgeLinkRevoked => 'Revoked a judge link',
            self::PlatformAdminAdded => 'Added a platform admin',
            self::PlatformAdminEmailMoved => 'Moved the platform admin to a new email',
            self::PasswordChanged => 'Changed a password',
            self::OtherDevicesSignedOut => 'Signed out their other devices',
            self::SignInEmailChanged => 'Changed the email of their own account',
            self::TwoStepOn => 'Turned on two-step sign-in',
            self::TwoStepOff => 'Turned off two-step sign-in',
            self::RecoveryCodesMade => 'Made new recovery codes',
            self::RecoveryCodeUsed => 'Used a recovery code',
            self::SignedIn => 'Signed in',
            self::SignedOut => 'Signed out',
            self::SignInFailed => 'Failed to sign in',
            self::Downloaded => 'Downloaded a file',
        };
    }

    /** A key of GROUPS. */
    public function group(): string
    {
        return match ($this) {
            self::PaymentApproved, self::PaymentDenied, self::PaymentCancelled, self::CorrectionApproved, self::CorrectionRejected,
            self::CorrectionRetried, self::CorrectionClosed, self::MoneySwept, self::ShortfallSettled, self::PaidAgain,
            self::RecordedFromStripe, self::OwedTransfersRetried, self::CreditsBought, self::PurchasePaymentStarted,
            self::PurchaseCancelled, self::CreditsGiven, self::PayrollCorrected, self::ProgramFeeRequested, self::ProgramFeeNoted => 'money',
            self::PaymentLimitsChanged, self::MerchantFeeChanged, self::EmployerProgramChanged, self::PayrollRatesChanged, self::PartnershipChanged,
            self::DistrictProgramChanged, self::DistrictSignupChanged, self::ApplicationApproved, self::ApplicationDeclined,
            self::ShopConfirmed, self::ShopCheckNoted, self::ShopSuspended, self::ShopReopened, self::PayoutsPaused, self::PayoutsResumed, self::ShopClosed, self::ShopChangeApproved, self::ShopChangeDeclined, self::EligibilityDecided, self::DemoMerchantsConnected, self::OperatingAccountCreated => 'settings',
            self::InviteMade, self::InviteRevoked, self::InviteUsed, self::AccessRemoved, self::EmployeeLeavingChanged, self::SignInMove, self::EmployeeGroupChanged, self::PayrollNumberChanged, self::JudgeLinkMade, self::JudgeLinkRevoked,
            self::PlatformAdminAdded, self::PlatformAdminEmailMoved => 'access',
            self::PasswordChanged, self::OtherDevicesSignedOut, self::SignInEmailChanged, self::TwoStepOn, self::TwoStepOff, self::RecoveryCodesMade, self::RecoveryCodeUsed => 'security',
            self::SignedIn, self::SignedOut, self::SignInFailed => 'sign-in',
            self::Downloaded => 'downloads',
        };
    }

    /**
     * Sign-ins and downloads are deleted after retention.audit_sign_in_months.
     * Everything else is kept 7 years, and no command deletes it.
     */
    public function isShortLived(): bool
    {
        return in_array($this->group(), ['sign-in', 'downloads'], true);
    }

    /**
     * Money, settings and access: saved in the same transaction as the change,
     * so there is never one without the other. The rest never stops a sign-in
     * or a recovery if the log can't be written.
     */
    public function mustBeSaved(): bool
    {
        return in_array($this->group(), ['money', 'settings', 'access'], true);
    }

    /** @return list<string> the only details this action may carry */
    public function fields(): array
    {
        return match ($this) {
            self::PaymentApproved, self::PaymentDenied, self::PaymentCancelled => ['amount_cents', 'returned_to'],
            self::CorrectionApproved, self::CorrectionRejected, self::CorrectionRetried, self::CorrectionClosed => ['kind', 'amount_cents'],
            self::MoneySwept, self::PaidAgain, self::CreditsBought, self::PurchasePaymentStarted, self::PurchaseCancelled => ['amount_cents'],
            self::ShortfallSettled => ['method', 'amount_cents'],
            self::RecordedFromStripe, self::OwedTransfersRetried, self::ProgramFeeNoted, self::OperatingAccountCreated, self::OtherDevicesSignedOut,
            self::RecoveryCodeUsed, self::PlatformAdminAdded, self::PlatformAdminEmailMoved => [],
            self::CreditsGiven => ['employees', 'each_cents', 'total_cents', 'occasion', 'tax_cover'],
            self::PayrollCorrected => ['kind', 'amount_cents'],
            self::PayrollRatesChanged => ['other_employer_bps', 'other_employee_bps', 'previous_other_employer_bps', 'previous_other_employee_bps'],
            self::PayrollNumberChanged => ['change'],
            self::ProgramFeeRequested => ['amount_cents', 'program_year'],
            self::PaymentLimitsChanged => ['payment_cents', 'daily_cents', 'previous_payment_cents', 'previous_daily_cents'],
            self::MerchantFeeChanged => ['fee_bps', 'fixed_cents', 'previous_bps', 'previous_fixed_cents'],
            self::EmployerProgramChanged => ['monthly_budget_cents', 'monthly_allowance_cents', 'previous_monthly_budget_cents', 'previous_monthly_allowance_cents', 'occasions_changed'],
            self::PartnershipChanged => ['status', 'previous_status', 'exclusive', 'revenue_share_bps', 'previous_revenue_share_bps'],
            self::DistrictProgramChanged => ['member_businesses', 'previous_member_businesses', 'program_starts_on', 'previous_program_starts_on'],
            self::DistrictSignupChanged => ['kind', 'change'],
            self::ApplicationApproved, self::ApplicationDeclined, self::ShopConfirmed, self::ShopCheckNoted,
            self::ShopSuspended, self::ShopReopened, self::PayoutsPaused, self::PayoutsResumed, self::ShopClosed, self::ShopChangeApproved, self::ShopChangeDeclined => [],
            self::EligibilityDecided => ['decision', 'ai_classification'],
            self::DemoMerchantsConnected => ['done', 'total'],
            self::InviteMade, self::InviteUsed, self::InviteRevoked => ['role', 'organization_type', 'organization_id', 'replaces_invite'],
            self::AccessRemoved => ['role', 'organization_type', 'organization_id', 'user_id', 'invites_revoked'],
            self::EmployeeLeavingChanged => ['left'],
            self::SignInMove => ['step'],
            self::EmployeeGroupChanged => ['change', 'employees', 'monthly_cents', 'previous_monthly_cents'],
            self::JudgeLinkMade => ['first', 'public'],
            self::JudgeLinkRevoked => ['public'],
            self::PasswordChanged, self::SignedOut => ['how'],
            self::TwoStepOn, self::TwoStepOff, self::RecoveryCodesMade => ['platform_admin'],
            self::SignInEmailChanged => ['kind'],
            self::SignedIn => ['remembered'],
            self::SignInFailed => ['step'],
            self::Downloaded => ['report'],
        };
    }
}
