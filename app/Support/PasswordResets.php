<?php

namespace App\Support;

/**
 * Whether "Forgot password?" can email a reset link: only while email
 * through Amazon SES is on (ADR 0047 step 10). Otherwise the login page says
 * to contact the admin, as before.
 */
class PasswordResets
{
    public static function byEmail(): bool
    {
        return EmailDelivery::active();
    }
}
