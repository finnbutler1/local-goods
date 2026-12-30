<?php

namespace App\Enums;

/** Every kind of email Local Goods sends (ADR 0047 step 10). Stored on email_sends. */
enum EmailType: string
{
    case Test = 'test';
    case Invite = 'invite';
    case VerifyEmail = 'verify_email';
    case PasswordReset = 'password_reset';
    case ContactReply = 'contact_reply';
    case MerchantApplicationDecision = 'merchant_application_decision';
    case ConfirmApplicationEmail = 'confirm_application_email';
    case MerchantApplicationCorrection = 'merchant_application_correction';
    case EmployerApplicationDeclined = 'employer_application_declined';
    case EmployerTermsChanged = 'employer_terms_changed';
    case Alert = 'alert';
    case ReviewReminder = 'review_reminder';
    case PaymentDecided = 'payment_decided';
    case LeftEmployer = 'left_employer';
    case ConfirmSignInEmail = 'confirm_sign_in_email';
    case AddressInUse = 'address_in_use';
    case SignInMoved = 'sign_in_moved';
    case SignInNotice = 'sign_in_notice';

    /** Null = essential: always sent, no unsubscribe. */
    public function category(): ?EmailCategory
    {
        return match ($this) {
            self::MerchantApplicationDecision, self::MerchantApplicationCorrection, self::EmployerApplicationDeclined => EmailCategory::ApplicationUpdates,
            self::EmployerTermsChanged => EmailCategory::TermsUpdates,
            self::PaymentDecided => EmailCategory::PaymentUpdates,
            default => null,
        };
    }

    /** Its link can open the account, so it never goes to a sign-in address an old employer controls (ADR 0061). */
    public function opensAccount(): bool
    {
        return in_array($this, [self::PasswordReset, self::VerifyEmail, self::ConfirmSignInEmail], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Test => 'Test email',
            self::Invite => 'Invite link',
            self::VerifyEmail => 'Confirm your email address',
            self::PasswordReset => 'Password reset link',
            self::ContactReply => 'Reply to your message',
            self::MerchantApplicationDecision => 'Decision on a shop application',
            self::ConfirmApplicationEmail => 'Confirm the email on a shop application',
            self::MerchantApplicationCorrection => 'Shop application needs a correction',
            self::EmployerApplicationDeclined => 'Decision on an employer application',
            self::EmployerTermsChanged => 'Employer terms changed',
            self::Alert => 'Alert to Local Goods',
            self::ReviewReminder => 'Payments waiting for a decision',
            self::PaymentDecided => 'A payment that waited was decided',
            self::LeftEmployer => 'You left an employer',
            self::ConfirmSignInEmail => 'Confirm a new email for your account',
            self::AddressInUse => 'Your address was typed by someone else',
            self::SignInMoved => 'Your sign-in moved',
            self::SignInNotice => 'A change to where you sign in',
        };
    }
}
