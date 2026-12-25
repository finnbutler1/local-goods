<?php

namespace App\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * The spam guard shared by the Contact page and the employer sign-up form
 * (ADR 0047 step 8): an encrypted time the form was shown. Sent in under
 * MIN_SECONDS looks like a bot; older than MAX_SECONDS is refused. A form
 * shown again after an error counts as shown before, so a person who only
 * sends it again is never taken for a bot.
 */
final class FormTimingToken
{
    /** The field that carries it. */
    public const FIELD = 'started';

    public const MIN_SECONDS = 3;

    public const MAX_SECONDS = 2 * 60 * 60;

    public static function make(): string
    {
        $again = self::shownAt(request()->hasSession() ? request()->old(self::FIELD) : null) !== null;

        return Crypt::encryptString((string) (now()->getTimestamp() - ($again ? self::MIN_SECONDS : 0)));
    }

    /** When the form was shown (Unix time), or null if the token is missing or not ours. */
    public static function shownAt(mixed $token): ?int
    {
        if (! is_string($token) || $token === '' || strlen($token) > 1000) {
            return null;
        }

        try {
            $value = Crypt::decryptString($token);
        } catch (DecryptException) {
            return null;
        }

        return ctype_digit($value) ? (int) $value : null;
    }

    /** Missing, not ours, or open longer than MAX_SECONDS. */
    public static function expired(mixed $token): bool
    {
        $shownAt = self::shownAt($token);

        return $shownAt === null || now()->getTimestamp() - $shownAt > self::MAX_SECONDS;
    }

    /** Sent faster than a person could fill the form in. */
    public static function tooFast(mixed $token): bool
    {
        $shownAt = self::shownAt($token);

        return $shownAt !== null && now()->getTimestamp() - $shownAt < self::MIN_SECONDS;
    }
}
