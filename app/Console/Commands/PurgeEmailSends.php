<?php

namespace App\Console\Commands;

use App\Models\EmailSend;
use Illuminate\Console\Command;

/**
 * Deletes send-log rows older than config('retention.email_send_days') (90;
 * ADR 0047 step 10). Prints a count only. Runs daily from the scheduler;
 * --dry-run only counts.
 */
class PurgeEmailSends extends Command
{
    protected $signature = 'email-sends:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete email send-log rows older than 90 days';

    public function handle(): int
    {
        $days = (int) config('retention.email_send_days', 90);
        $old = EmailSend::where('created_at', '<', now()->subDays($days));
        $count = $old->count();

        if (! $this->option('dry-run') && $count > 0) {
            $old->delete();
        }

        $verb = $this->option('dry-run') ? 'Would delete' : 'Deleted';
        $this->info("{$verb} {$count} email send-log row(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
