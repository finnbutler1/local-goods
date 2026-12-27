<?php

// Alerts to Local Goods itself (ADR 0055). Limits here are for alerts only:
// nothing in a payment, a page or the ledger reads them.
return [

    // Where alerts go. Beanstalk only, never in a deploy file or seeder
    // (AlertsPageTest). Unset = no alert email. Email must be on too. Read only by
    // App\Support\AlertAddress; alerts reach it even if it is also a reviewer's login.
    'email' => env('ALERT_EMAIL'),

    // What requests write to; alerts:check empties it every five minutes.
    // Full = later lines are dropped, so errors can never fill the disk.
    'file' => storage_path('logs/alerts.jsonl'),
    'file_max_bytes' => 1024 * 1024,

    // The same app error this many times in this many minutes is urgent.
    'repeated_error_count' => 5,
    'repeated_error_minutes' => 15,

    // Emails about repeated app errors in one day in DC. Nothing else has a limit.
    'app_error_emails_per_day' => 6,

    // Fixed once it has stayed clear this long.
    'fixed_after_minutes' => 30,

    'summary_hour' => 8,
    'timezone' => 'America/New_York',

    'disk_percent' => 85,
    'memory_percent' => 90,
    'memory_minutes' => 15,

    // The scheduler is late after this long; after a deploy or restart it has as long to start.
    'scheduler_late_minutes' => 15,
    // The Daily Check retries once an hour, so after a gap it gets this long to catch up.
    'daily_check_catch_up_minutes' => 90,
];
