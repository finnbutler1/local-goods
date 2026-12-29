<?php

namespace App\Enums;

/**
 * Optional email a person can turn off (ADR 0047 step 10): on Your account,
 * or with the one-click unsubscribe link in each such email. Essential email
 * (invite links, confirming an address, password reset, replies to a
 * message you sent us) has no category and is always sent.
 */
enum EmailCategory: string
{
    case ApplicationUpdates = 'application_updates';
    case TermsUpdates = 'terms_updates';
    case PaymentUpdates = 'payment_updates';

    public function label(): string
    {
        return match ($this) {
            self::ApplicationUpdates => 'Decisions and questions on an application to join',
            self::TermsUpdates => 'Changes to the employer terms',
            self::PaymentUpdates => 'Decisions on a payment that waited for a person',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::ApplicationUpdates => 'When a business improvement district approves or declines a shop or employer application you sent, or needs you to correct it.',
            self::TermsUpdates => 'When the employer terms change and HR admins need to accept them again.',
            self::PaymentUpdates => 'When a payment you made, or a payment to your shop, had to wait for a person and has been decided. The email never says which shop, how much or what was decided.',
        };
    }
}
