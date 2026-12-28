<?php

namespace App\Support;

/**
 * One plain email address, as people write theirs: name@example.com. The
 * mail standards also allow quoted names, comments and domains in brackets;
 * nobody signs up with one, so Local Goods refuses them. Letters from other
 * alphabets are fine. PlainEmailValidator uses this for every "email"
 * validation rule, and Outbox asks it again before anything is sent.
 */
class PlainEmail
{
    public const MAX_LENGTH = 254;

    public static function is(string $address): bool
    {
        // Length first, so nothing below reads a very long text.
        return strlen($address) <= self::MAX_LENGTH
            // One @, and no spaces, control or hidden characters, quotes, brackets, commas, colons, semicolons or backslashes.
            && preg_match('/^[^\s\p{C}\p{Z}"()<>\[\],:;\\\\@]+@[^\s\p{C}\p{Z}"()<>\[\],:;\\\\@]+\z/u', $address) === 1;
    }
}
