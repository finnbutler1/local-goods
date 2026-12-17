<?php

namespace App\Services\Email;

use App\Enums\EmailCategory;
use App\Models\EmailOptOut;
use App\Support\EmailHash;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\URL;

/**
 * The only place optional email is turned off or back on (ADR 0047 step
 * 10). Keyed by a hash of the address (EmailHash), because applicants have
 * no account. Essential email ignores this.
 */
class EmailOptOuts
{
    public static function isOptedOut(string $email, EmailCategory $category): bool
    {
        return EmailOptOut::where('email_hash', EmailHash::of($email))->where('category', $category->value)->exists();
    }

    /** @return list<EmailCategory> */
    public static function optedOutFor(string $email): array
    {
        return EmailOptOut::where('email_hash', EmailHash::of($email))->orderBy('category')->get()
            ->map(fn (EmailOptOut $o) => $o->category)->values()->all();
    }

    /** Idempotent: turning off twice keeps one row. */
    public static function stopByHash(string $hash, EmailCategory $category): void
    {
        if (EmailOptOut::where('email_hash', $hash)->where('category', $category->value)->exists()) {
            return;
        }
        try {
            EmailOptOut::create(['email_hash' => $hash, 'category' => $category, 'created_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            // Two presses at once: the other one made it.
        }
    }

    public static function stop(string $email, EmailCategory $category): void
    {
        self::stopByHash(EmailHash::of($email), $category);
    }

    public static function start(string $email, EmailCategory $category): void
    {
        EmailOptOut::where('email_hash', EmailHash::of($email))->where('category', $category->value)->delete();
    }

    /**
     * The one-click unsubscribe link: signed, never expires, and carries the
     * hash of the address, never the address (NoEmailInUrlsTest).
     */
    public static function unsubscribeUrl(EmailCategory $category, string $email): string
    {
        return URL::signedRoute('email.unsubscribe', ['c' => $category->value, 'e' => EmailHash::of($email)]);
    }
}
