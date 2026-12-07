<?php

namespace App\Enums;

/** "I'm a…" on the Contact page. */
enum ContactSenderType: string
{
    case Bid = 'bid';
    case Employer = 'employer';
    case Merchant = 'merchant';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Bid => 'Business Improvement District (BID)',
            self::Employer => 'Employer',
            self::Merchant => 'Merchant (shop, restaurant or service)',
            self::Other => 'Other',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::Bid => 'BID',
            self::Employer => 'Employer',
            self::Merchant => 'Merchant',
            self::Other => 'Other',
        };
    }
}
