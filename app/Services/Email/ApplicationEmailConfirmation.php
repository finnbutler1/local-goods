<?php

namespace App\Services\Email;

use App\Enums\EmailSendStatus;
use App\Mail\ConfirmApplicationEmail;
use App\Models\MerchantApplication;
use App\Support\EmailDelivery;
use App\Support\EmailHash;
use Illuminate\Support\Facades\URL;

/**
 * Confirming the email address on a merchant application (ADR 0058). The link
 * is signed and names a keyed hash of the address, never the address. Opening
 * it only shows a button, so a mail scanner confirms nothing. It signs nobody
 * in and shows nothing of the application.
 */
class ApplicationEmailConfirmation
{
    public const LINK_DAYS = 7;

    public function __construct(private Outbox $outbox) {}

    /** Asked for: email is on and the address isn't confirmed yet. */
    public static function isNeeded(MerchantApplication $application): bool
    {
        return EmailDelivery::active() && ! $application->is_sample && $application->email_confirmed_at === null
            && $application->status !== MerchantApplication::DECLINED;
    }

    public static function link(MerchantApplication $application): string
    {
        return URL::temporarySignedRoute('apply.email.show', now()->addDays(self::LINK_DAYS), [
            'application' => $application->id, 'hash' => EmailHash::of($application->contact_email),
        ]);
    }

    /** After the application is saved, never inside a transaction. Not needed: nothing. */
    public function send(MerchantApplication $application): EmailSendStatus
    {
        return self::isNeeded($application)
            ? $this->outbox->send(new ConfirmApplicationEmail(self::link($application), self::LINK_DAYS), $application->contact_email, null, 'merchant_application:'.$application->id)
            : EmailSendStatus::Off;
    }

    /** False when the application now has another address. Doing it again changes nothing. */
    public static function confirm(MerchantApplication $application, string $hash): bool
    {
        if (! hash_equals(EmailHash::of($application->contact_email), $hash)) {
            return false;
        }
        // The address again in the same update: a correction at this moment must not end up confirmed.
        MerchantApplication::whereKey($application->id)->where('contact_email', $application->contact_email)->whereNull('email_confirmed_at')
            ->update(['email_confirmed_at' => now()]);

        return MerchantApplication::whereKey($application->id)->whereNotNull('email_confirmed_at')->exists();
    }
}
