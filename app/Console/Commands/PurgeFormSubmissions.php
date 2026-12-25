<?php

namespace App\Console\Commands;

use App\Models\FormSubmission;
use Illuminate\Console\Command;

/**
 * Deletes the notes that a form was sent (ADR 0052) after
 * config('retention.form_submission_days') (30). The records the forms made
 * are never touched. A page that old can't be sent again: its key stopped
 * working after a day (FormKey). Prints a count only. Runs daily from the
 * scheduler; --dry-run only counts.
 */
class PurgeFormSubmissions extends Command
{
    protected $signature = 'form-submissions:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete the notes of which forms were sent after 30 days';

    public function handle(): int
    {
        $days = (int) config('retention.form_submission_days', 30);
        $old = FormSubmission::where('created_at', '<', now()->subDays($days));
        $count = $this->option('dry-run') ? $old->count() : $old->delete();

        $this->info(($this->option('dry-run') ? 'Would delete' : 'Deleted')." {$count} form submission(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
