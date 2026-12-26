<?php

namespace App\Console\Commands;

use App\Models\AlertProblem;
use App\Models\AlertSend;
use App\Models\AppError;
use Illuminate\Console\Command;

/**
 * Deletes old alert records (ADR 0055): fixed problems and alert emails after
 * config('retention.alert_months') (12), error counts after
 * config('retention.app_error_days') (90). Never a problem that is still open,
 * nor its email's row: without that row the problem would be emailed again.
 * Prints counts only. Runs daily from the scheduler; --dry-run only counts.
 */
class PurgeAlerts extends Command
{
    protected $signature = 'alerts:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete fixed problems and alert emails after a year, and error counts after 90 days';

    public function handle(): int
    {
        $months = (int) config('retention.alert_months', 12);
        $days = (int) config('retention.app_error_days', 90);
        $before = now()->subMonthsNoOverflow($months);

        $problems = AlertProblem::whereNotNull('fixed_at')->where('fixed_at', '<', $before);
        $open = AlertProblem::open()->whereNotNull('start_email_id')->pluck('start_email_id');
        $emails = AlertSend::where('created_at', '<', $before)->whereNotIn('id', $open);
        $errors = AppError::where('period_start', '<', now()->subDays($days));

        $done = $this->option('dry-run') ? 'Would delete' : 'Deleted';
        $count = fn ($query) => $this->option('dry-run') ? $query->count() : $query->delete();
        $this->info("{$done} {$count($problems)} fixed problem(s) and {$count($emails)} alert email record(s) older than {$months} months, and {$count($errors)} error count(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
