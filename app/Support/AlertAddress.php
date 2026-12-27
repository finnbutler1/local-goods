<?php

namespace App\Support;

/**
 * The one address alerts go to (ADR 0055): ALERT_EMAIL, set by the site owner
 * in Beanstalk. The only place it is read. Never show or log it.
 */
class AlertAddress
{
    /** Null when it isn't set, or isn't one plain email address. */
    public static function get(): ?string
    {
        $address = self::setting();

        return filter_var($address, FILTER_VALIDATE_EMAIL) === false ? null : $address;
    }

    /** Exactly this address, letter for letter. */
    public static function is(string $to): bool
    {
        return self::get() !== null && $to === self::get();
    }

    /** Why alert emails are off, in words for the platform admin; null when they are on. Never the address. */
    public static function whyOff(): ?string
    {
        return match (true) {
            self::setting() === '' => 'ALERT_EMAIL is not set in Beanstalk.',
            self::get() === null => 'The app refused the address in ALERT_EMAIL: it is not one plain email address.',
            ! EmailDelivery::active() => 'Email is off: MAIL_MAILER is not set to "ses" in Beanstalk.',
            default => null,
        };
    }

    private static function setting(): string
    {
        return trim((string) config('alerts.email'));
    }
}
