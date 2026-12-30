<?php

namespace App\Services\Auth;

use Illuminate\Auth\EloquentUserProvider;
use SensitiveParameter;

/**
 * Finds the account for "Forgot password?" by the address people sign in with,
 * or by a confirmed personal one (ADR 0061). Only for password resets: signing
 * in still takes the sign-in address alone.
 */
class ResetAccountProvider extends EloquentUserProvider
{
    public function retrieveByCredentials(#[SensitiveParameter] array $credentials)
    {
        $email = strtolower((string) ($credentials['email'] ?? ''));
        if ($email === '') {
            return null;
        }

        return $this->newModelQuery()->where('email', $email)->first()
            ?? $this->newModelQuery()->where('personal_email', $email)->whereNotNull('personal_email_confirmed_at')->first();
    }
}
