<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Services\Auth\SignInEmail;
use App\Support\DemoLogins;
use App\Support\EmailDelivery;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function reset(User $user, array $input): void
    {
        // Reset emails never reach a demo login, a judge or a removed login (Outbox); refuse here too.
        if (DemoLogins::isSharedLogin($user)) {
            throw ValidationException::withMessages(['email' => DemoLogins::PASSWORD_LOCKED]);
        }
        if (DemoLogins::passwordSetByDeploy($user)) {
            throw ValidationException::withMessages(['email' => 'This account\'s password is set in Beanstalk, so it can\'t be reset by email.']);
        }
        if ($user->isReadOnly() || $user->revoked_at !== null) {
            throw ValidationException::withMessages(['email' => 'This account can\'t reset its password.']);
        }

        // Their old employer controls the only address we could have sent a link to (ADR 0061).
        $linkWentTo = SignInEmail::forLinks($user) ?? throw ValidationException::withMessages(['email' => 'This account can\'t reset its password by email.']);

        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        $user->forceFill([
            'password' => Hash::make($input['password']),
            // The link reached this inbox, so the address is confirmed (ADR 0047 step 10).
            ...(EmailDelivery::active() && $linkWentTo === $user->email && $user->email_verified_at === null ? ['email_verified_at' => now()] : []),
        ])->save();
    }
}
