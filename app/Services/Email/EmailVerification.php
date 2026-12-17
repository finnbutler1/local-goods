<?php

namespace App\Services\Email;

use App\Enums\EmailSendStatus;
use App\Mail\VerifyEmail;
use App\Models\User;
use App\Support\DemoLogins;
use App\Support\EmailDelivery;
use App\Support\EmailHash;
use Illuminate\Support\Facades\URL;

/**
 * Confirming an email address (ADR 0047 step 10). Only accounts made by an
 * invite or a merchant application since step 10 must confirm
 * (users.email_verification_required); demo logins, judges, sandbox logins
 * and every account from before never do. With email off nobody is asked.
 *
 * Until confirmed, EnsureEmailVerified refuses buying, giving, inviting,
 * accepting the employer terms and setting up payouts.
 */
class EmailVerification
{
    public const LINK_MINUTES = 60;

    public const NEEDED = 'Confirm your email address first: use the link we emailed you, or send a new one from the banner at the top of the page.';

    public function __construct(private Outbox $outbox) {}

    public static function mustConfirm(?User $user): bool
    {
        return $user !== null
            && EmailDelivery::active()
            && $user->email_verification_required
            && $user->email_verified_at === null
            && ! $user->isReadOnly()
            && ! DemoLogins::isSharedLogin($user);
    }

    /** Signed, an hour; names the login's id and a keyed hash of its address, never the address. */
    public static function link(User $user): string
    {
        return URL::temporarySignedRoute('verification.verify', now()->addMinutes(self::LINK_MINUTES), [
            'id' => $user->id, 'hash' => EmailHash::of($user->email),
        ]);
    }

    /** Called after the account's transaction committed. Off or already confirmed: nothing. */
    public function send(User $user): EmailSendStatus
    {
        if (! self::mustConfirm($user)) {
            return EmailSendStatus::Off;
        }

        return $this->outbox->send(new VerifyEmail(self::link($user), self::LINK_MINUTES), $user->email, $user);
    }

    /** The link was opened by the signed-in login it names. Idempotent. */
    public static function confirm(User $user, string $hash): bool
    {
        if (! hash_equals(EmailHash::of($user->email), $hash)) {
            return false;
        }
        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return true;
    }

    /** "j…@example.org": the banner names the inbox without spelling it out on screen. */
    public static function masked(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).'…@'.$domain;
    }
}
