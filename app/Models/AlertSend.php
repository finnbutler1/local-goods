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

    public const FAILED = 'failed';

    protected $table = 'alert_emails';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['attempted_at' => 'datetime', 'sent_at' => 'datetime'];
    }
}
