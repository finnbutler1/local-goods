<?php

namespace App\Console\Commands;

use App\Models\AdminAuditEvent;
use Illuminate\Console\Command;

/**
 * Deletes old sign-in, failed sign-in and download lines from the audit log
 * (ADR 0056) after config('retention.audit_sign_in_months') (12). Never a
 * money, settings, access, password or two-step line: those are kept 7 years
 * and no command deletes them. Prints a count only. Runs daily; --dry-run
 * only counts.
 */
class PurgeAuditLog extends Command
{
    protected $signature = 'audit-log:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete sign-in and download lines from the audit log after a year';

    public function handle(): int
    {
        $months = (int) config('retention.audit_sign_in_months', 12);
        $old = AdminAuditEvent::shortLived()->where('occurred_at', '<', now()->subMonthsNoOverflow($months));

        $count = $this->option('dry-run') ? $old->count() : $old->delete();
        $this->info(($this->option('dry-run') ? 'Would delete' : 'Deleted')." {$count} audit log line(s) about sign-ins and downloads older than {$months} months.");

        return self::SUCCESS;
    }
}
