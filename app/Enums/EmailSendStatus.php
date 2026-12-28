<?php

namespace App\Enums;

/** What happened to one email (ADR 0047 step 10). */
enum EmailSendStatus: string
{
    /** Handed to Amazon SES. SES may still drop it (its suppression list); we can't see that. */
    case Sent = 'sent';
    /** Email is switched off (MAIL_MAILER isn't "ses"), or this is a sandbox. Never logged. */
    case Off = 'off';
    /** Not one plain address, a demo, sandbox or judge address, a shared demo login or a removed login. */
    case Refused = 'refused';
    /** The person turned this kind of email off. */
    case OptedOut = 'opted_out';
    /** SES refused it or didn't answer. */
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Sent => 'Sent',
            self::Off => 'Not sent: email is off',
            self::Refused => 'Not sent: address not allowed',
            self::OptedOut => 'Not sent: turned off by the person',
            self::Failed => 'Not sent: the email service failed',
        };
    }
}
