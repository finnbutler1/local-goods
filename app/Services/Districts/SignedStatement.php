<?php

namespace App\Services\Districts;

use App\Models\MerchantApplication;
use App\Models\MerchantApplicationStatement;

/**
 * What an applicant signs (ADR 0058). Never edit a wording that is here: an
 * application says which one was signed. A new wording is a new line with its
 * date, and becomes the current one. ShopAnswersTest keeps the old ones.
 */
final class SignedStatement
{
    public const WORDINGS = [
        '2026-12-28' => 'I may act for this business, and these answers are true.',
    ];

    public static function currentVersion(): string
    {
        return array_key_last(self::WORDINGS);
    }

    public static function current(): string
    {
        return self::WORDINGS[self::currentVersion()];
    }

    /** Inside the transaction that saves the answers. */
    public static function sign(MerchantApplication $application): MerchantApplicationStatement
    {
        return MerchantApplicationStatement::create([
            'merchant_application_id' => $application->id, 'name' => $application->applicant_name, 'role' => $application->applicant_role,
            'wording_version' => self::currentVersion(), 'answers' => ApplicantAnswers::of($application), 'signed_at' => now(),
        ]);
    }
}
