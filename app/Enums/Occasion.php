<?php

namespace App\Enums;

/**
 * Why an employer handed credits to an employee. Monthly is the regular
 * allowance; the other three are optional and switched on in the program
 * setup by giving them an amount (stored on the employer). A residential
 * building (ADR 0062) has three of its own; OrganizationKind::occasions()
 * says which kind of organization has which.
 */
enum Occasion: string
{
    case Monthly = 'monthly';
    case Welcome = 'welcome';
    case Birthday = 'birthday';
    case Recognition = 'recognition';
    case MoveIn = 'move_in';
    case Renewal = 'renewal';
    case Referral = 'referral';

    public function label(): string
    {
        return match ($this) {
            self::Monthly => 'Monthly allowance',
            self::Welcome => 'New-hire welcome',
            self::Birthday => 'Birthday',
            self::Recognition => 'Recognition award',
            self::MoveIn => 'Move-in welcome',
            self::Renewal => 'Lease renewal',
            self::Referral => 'Resident referral',
        };
    }

    /** For grouped rows like "Welcome · 40 employees". */
    public function shortLabel(): string
    {
        return match ($this) {
            self::Monthly => 'Monthly allowance',
            self::Welcome => 'Welcome',
            self::Birthday => 'Birthday',
            self::Recognition => 'Recognition',
            self::MoveIn => 'Move-in',
            self::Renewal => 'Renewal',
            self::Referral => 'Referral',
        };
    }

    /** The employers column holding this occasion's amount. */
    public function column(): string
    {
        return match ($this) {
            self::Monthly => 'monthly_allowance_cents',
            self::Welcome => 'welcome_cents',
            self::Birthday => 'birthday_cents',
            self::Recognition => 'recognition_cents',
            self::MoveIn => 'move_in_cents',
            self::Renewal => 'renewal_cents',
            self::Referral => 'referral_cents',
        };
    }

    /** @return list<self> An employer's optional ones, in the order the setup form shows them. */
    public static function optional(): array
    {
        return [self::Welcome, self::Birthday, self::Recognition];
    }
}
