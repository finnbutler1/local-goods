<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Deletes Feedback button entries older than
 * config('retention.feedback_months') (12), by when they were sent. Runs
 * daily from the scheduler; prints a count only, never a comment or name.
 */
class PurgeFeedback extends Command
{
    protected $signature = 'feedback:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete feedback older than 12 months';

    public function handle(): int
    {
        $months = (int) config('retention.feedback_months', 12);
        $old = DB::table('feedback')->where('created_at', '<', now()->subMonths($months));
        $count = $old->count();

        if (! $this->option('dry-run') && $count > 0) {
            $old->delete();
        }

        $verb = $this->option('dry-run') ? 'Would delete' : 'Deleted';
        $this->info("{$verb} {$count} feedback entr".($count === 1 ? 'y' : 'ies')." older than {$months} months.");

        return self::SUCCESS;
    }
}
