<?php

namespace App\Console\Commands;

use App\Models\Employee;
use Illuminate\Console\Command;

/**
 * Clears the work email an uploaded employee list gave us (ADR 0061), when
 * HR hasn't sent that person's invite config('retention.invite_email_days')
 * (30) after adding them. The person stays on the list. Prints a count only.
 * Runs daily from the scheduler; --dry-run only counts.
 */
class PurgeInviteEmails extends Command
{
    protected $signature = 'invite-emails:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Clear work emails from uploaded lists that were never used for an invite, after 30 days';

    public function handle(): int
    {
        $days = (int) config('retention.invite_email_days', 30);
        // The address is only ever saved in the moment the person is added.
        $old = Employee::whereNotNull('invite_email')->where('created_at', '<', now()->subDays($days));
        $count = $this->option('dry-run') ? $old->count() : $old->update(['invite_email' => null]);

        $this->info(($this->option('dry-run') ? 'Would delete' : 'Deleted')." {$count} unused invite address(es) from uploaded lists, older than {$days} days.");

        return self::SUCCESS;
    }
}
