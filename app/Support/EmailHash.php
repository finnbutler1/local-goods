<?php

namespace App\Support;

/**
 * A keyed hash of an email address (HMAC-SHA256 with APP_KEY) for the send
 * log, opt-outs and unsubscribe links (ADR 0047 step 10): it matches the same
 * address again, but the address can't be read back from it, and a link that
 * carries it never shows the address.
 */
class EmailHash
{
    public static function of(string $email): string
    {
        return hash_hmac('sha256', strtolower(trim($email)), (string) config('app.key'));
    }

    /** True for a value shaped like one of ours (64 lowercase hex). */
    public static function looksValid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{64}$/', $value) === 1;
    }
}
