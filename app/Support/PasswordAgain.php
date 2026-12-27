<?php

namespace App\Support;

use App\Models\User;
use App\Services\Sandbox\Sandbox;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The password again, right before the riskiest actions (ADR 0056): asked
 * every time, in the same form as the final confirm, so a signed-in computer
 * someone else sits down at isn't enough. Never remembered, logged or flashed.
 *
 * Actions with an "are you sure?" use Confirmation::withPassword(); Payment
 * Limits and two-step sign-in ask in their own form. All of them count wrong
 * passwords together, five a minute per account.
 */
final class PasswordAgain
{
    /** password_again[<the confirmation's key>]: one form can hold two actions. Kept out of old input (bootstrap/app.php). */
    public const FIELD = 'password_again';

    public const TRIES_PER_MINUTE = 5;

    public const WRONG = 'That is not your current password. Nothing was changed.';

    public const TOO_MANY = 'Too many wrong passwords. Nothing was changed. Wait a minute, then try again.';

    /** Sandbox logins have no password. */
    public static function asks(): bool
    {
        return ! Sandbox::active();
    }

    /** Null when it is this person's password. An empty one is not counted as a try. Never inside a transaction: a rollback would forget the try. */
    public static function problem(User $user, mixed $typed): ?string
    {
        if (! is_string($typed) || $typed === '') {
            return self::WRONG;
        }
        $key = 'password-again|'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::TRIES_PER_MINUTE)) {
            return self::TOO_MANY;
        }
        if (! Hash::check($typed, $user->password)) {
            RateLimiter::hit($key);

            return self::WRONG;
        }

        return null;
    }
}
