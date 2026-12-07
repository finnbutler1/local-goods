<?php

namespace App\Console\Commands;

use App\Models\ContactMessage;
use Illuminate\Console\Command;

/**
 * Deletes Contact page messages older than
 * config('localgoods.contact_retention_months') (12). Prints a count only,
 * never a name, email or message. Run by hand (nothing schedules it), with
 * --dry-run first to see the count.
 */
class PurgeContactMessages extends Command
{
    protected $signature = 'contact:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete Contact page messages older than 12 months';

    public function handle(): int
    {
        $months = (int) config('localgoods.contact_retention_months', 12);
        $old = ContactMessage::where('created_at', '<', now()->subMonths($months));
        $count = $old->count();

        if (! $this->option('dry-run')) {
            $old->delete();
        }

        $verb = $this->option('dry-run') ? 'Would delete' : 'Deleted';
        $this->info("{$verb} {$count} contact message(s) older than {$months} months.");

        return self::SUCCESS;
    }
}
