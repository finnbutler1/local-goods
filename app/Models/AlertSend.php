<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One alert email (ADR 0055): which kind, when, and whether it went. Never the address or the text. */
class AlertSend extends Model
{
    public const URGENT = 'urgent';

    public const APP_ERRORS = 'app_errors';

    public const FIXED = 'fixed';

    public const SUMMARY = 'summary';

    public const SAMPLE = 'sample';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    /** Not sent: an error in the app, a send that stopped half-way, or a row from before the two below existed. */
    public const FAILED = 'failed';

    /** The app refused the address in ALERT_EMAIL, before asking the email service. */
    public const REFUSED = 'refused';

    /** The email service refused it or did not answer. */
    public const SERVICE_FAILED = 'service_failed';

    public const NOT_SENT = [self::FAILED, self::REFUSED, self::SERVICE_FAILED];

    protected $table = 'alert_emails';

    protected $guarded = ['id'];

    /** What happened, in words for the Alerts page. Never the address. */
    public function outcome(): string
    {
        return match ($this->status) {
            self::SENT => 'Sent',
            self::SENDING => 'Sending',
            // The only rule left for an alert's address (Outbox): the blocked domains.
            self::REFUSED => 'Not sent. The app refused the address in ALERT_EMAIL: its domain is on the list of demo and example domains that never get email.',
            self::SERVICE_FAILED => 'Not sent. The email service refused it or did not answer.',
            default => 'Not sent. Something went wrong in the app before it was sent; the server\'s log may say what.',
        };
    }

    protected function casts(): array
    {
        return ['attempted_at' => 'datetime', 'sent_at' => 'datetime'];
    }
}
