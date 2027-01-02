<?php

namespace App\Support;

/** The two ways to pay, and where each one's form is (ADR 0066): on the shop's own page, or Pay when no shop is known. */
final class PayPage
{
    public const TO_GO = 'to-go';

    public const IN_PERSON = 'in-person';

    public const WAYS = [self::IN_PERSON, self::TO_GO];

    /** Where a form that came back with errors is shown again. */
    public static function form(string $way, mixed $merchantId): string
    {
        $known = is_scalar($merchantId) && ctype_digit((string) $merchantId) && strlen((string) $merchantId) < 19;

        return ($known ? route('shops.show', ['merchant' => (int) $merchantId, 'pay' => $way]) : route('pay', ['tab' => $way]))
            .($way === self::IN_PERSON ? '#pay' : '#redeem');
    }
}
