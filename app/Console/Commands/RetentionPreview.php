<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Shows, as counts only, what the daily retention purges would delete right
 * now, and how many reviewer accounts reviewers:retire would disable. Every
 * command runs with --dry-run (reviewers:retire is a dry run without
 * --apply), so nothing is written. For the server:
 * `sudo /var/app/current/scripts/artisan-as-webapp.sh retention:preview`.
 */
class RetentionPreview extends Command
{
    /** The purges the scheduler runs every day (routes/console.php), in that order. */
    public const DAILY_PURGES = [
        'sessions:purge',
        'cache:purge-expired',
        'address-lookups:purge',
        'contact:purge',
        'feedback:purge',
        'applications:purge',
        'employer-applications:purge',
        'memberships:purge',
        'invitations:purge',
        'email-sends:purge',
        'password-resets:purge',
        'form-submissions:purge',
        'sign-in-email-changes:purge',
        'invite-emails:purge',
        'payroll-numbers:purge',
        'alerts:purge',
        'audit-log:purge',
    ];

    protected $signature = 'retention:preview';

    protected $description = 'Count what the daily retention purges would delete now (writes nothing)';

    public function handle(): int
    {
        $this->line('Dry run of the daily retention purges: nothing is deleted.');
        foreach (self::DAILY_PURGES as $command) {
            $this->call($command, ['--dry-run' => true]);
        }

        $this->line('Reviewer accounts (run by hand only, never scheduled):');
        $this->call('reviewers:retire');

        return self::SUCCESS;
    }
}
