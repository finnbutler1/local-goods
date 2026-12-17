<?php

namespace App\Support;

use App\Services\Sandbox\Sandbox;

/**
 * Whether Local Goods sends email (ADR 0047 step 10). The one switch every
 * email feature reads: on only when MAIL_MAILER is exactly "ses" (Beanstalk
 * only, never in a deploy file: EmailDeployFilesTest) and never inside a
 * sandbox. Off, the app behaves as it did before email existed: copy links,
 * no password reset by email, no verification gate.
 */
class EmailDelivery
{
    public const MAILER = 'ses';

    /** Mailers that only keep mail in the process or the log, never deliver it. */
    private const NON_SENDING = [null, '', 'log', 'array'];

    /** Our own domain: the From address must be on it (SES identity uselocalgoods.com). */
    public const DOMAIN = 'uselocalgoods.com';

    public static function active(): bool
    {
        return config('mail.default') === self::MAILER && ! Sandbox::active();
    }

    /** "On" or "Off (log)", for the admin card. Never names an address or key. */
    public static function statusLabel(): string
    {
        return self::active() ? 'On' : 'Off ('.(config('mail.default') ?: 'no mailer').')';
    }

    /**
     * Problems production must refuse (ProductionConfig): another real mailer
     * would bypass this switch; on SES, the From address must be ours and the
     * instance role must be used, never access keys in the environment.
     */
    public static function problem(): ?string
    {
        $mailer = config('mail.default');

        if ($mailer !== self::MAILER && ! in_array($mailer, self::NON_SENDING, true)) {
            return 'MAIL_MAILER must be "ses" or unset: other mailers are not supported.';
        }
        if ($mailer !== self::MAILER) {
            return null;
        }
        $from = strtolower((string) config('mail.from.address'));
        if (! str_ends_with($from, '@'.self::DOMAIN)) {
            return 'The From address (MAIL_FROM_ADDRESS) must be an address at '.self::DOMAIN.' while MAIL_MAILER is "ses".';
        }
        if ((string) config('services.ses.key') !== '' || (string) config('services.ses.secret') !== '') {
            return 'AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY must be unset while MAIL_MAILER is "ses": email uses the Beanstalk instance role.';
        }

        return null;
    }
}
