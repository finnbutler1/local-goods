<?php

namespace App\Services\Roster;

use Illuminate\Support\Str;

/**
 * Could two names be one person, spelled another way (ADR 0061)? "José
 * Núñez", "Nunez, Jose", "JOSE A. NUNEZ" and "Jose Nunes" are close. It only
 * asks HR to look: two people can share a name, and it can't know nicknames.
 */
final class NameMatch
{
    /** Plain small letters, first name first, without titles in brackets, middle initials or marks. */
    public static function key(string $name): string
    {
        $name = preg_replace('/\(.*?\)/u', ' ', $name);
        if (substr_count($name, ',') === 1) {
            [$last, $first] = explode(',', $name);
            $name = $first.' '.$last;
        }
        // "O'Neil" and "Smith-Jones" are "oneil" and "smith jones".
        $plain = strtolower(Str::ascii(preg_replace('/[\'’`.]/u', '', $name)));
        $words = preg_split('/[^a-z0-9]+/', $plain, -1, PREG_SPLIT_NO_EMPTY);
        if ($words === []) {
            // A name in a script with no plain letters (李小龍): only exactly the same matches.
            return mb_strtolower(preg_replace('/[^\p{L}\p{M}]+/u', '', $name));
        }
        $long = array_filter($words, fn ($word) => strlen($word) > 1);

        return implode(' ', $long === [] ? $words : $long);
    }

    /** Both are keys. */
    public static function close(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b || self::sorted($a) === self::sorted($b)) {
            return true;
        }
        if (! mb_check_encoding($a.$b, 'ASCII')) {
            return false;
        }
        $shorter = min(strlen($a), strlen($b));
        $allowed = $shorter >= 9 ? 2 : ($shorter >= 6 ? 1 : 0);

        return $allowed > 0 && abs(strlen($a) - strlen($b)) <= $allowed && strlen($a) < 200 && strlen($b) < 200 && levenshtein($a, $b) <= $allowed;
    }

    private static function sorted(string $key): string
    {
        $words = explode(' ', $key);
        sort($words);

        return implode(' ', $words);
    }
}
