<?php

namespace App\Console\Commands;

use App\Models\SignInEmailChange;
use App\Services\Auth\SignInEmailChanges;
use Illuminate\Console\Command;

/**
 * Deletes requests to add or move a sign-in email (ADR 0061), which hold the
 * new address, config('retention.sign_in_email_change_days') (30) after they
 * were finished, stopped or ran out. Prints a count only. Runs daily from the
 * scheduler; --dry-run only counts.
 */
class PurgeSignInEmailChanges extends Command
{
    protected $signature = 'sign-in-email-changes:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete finished or stopped requests to change a sign-in email after 30 days';

    public function handle(): int
    {
        // Never sooner than three wrong answers block a new move.
        $days = max(SignInEmailChanges::BLOCK_DAYS, (int) config('retention.sign_in_email_change_days', 30));
        $before = now()->subDays($days);
        $old = SignInEmailChange::where('updated_at', '<', $before)->where(fn ($q) => $q->where('completed_at', '<', $before)->orWhere('cancelled_at', '<', $before)
            ->orWhere(fn ($q) => $q->where('expires_at', '<', $before)->whereNull('proved_at'))
            ->orWhere('created_at', '<', now()->subDays($days + SignInEmailChanges::MAX_DAYS)));
        $count = $this->option('dry-run') ? $old->count() : $old->delete();

        $this->info(($this->option('dry-run') ? 'Would delete' : 'Deleted')." {$count} sign-in email change(s) that ended more than {$days} days ago.");

        return self::SUCCESS;
    }
}
