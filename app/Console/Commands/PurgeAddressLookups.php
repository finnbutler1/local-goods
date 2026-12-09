<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Deletes address lookups (the district address checker and the Apply form)
 * older than config('retention.address_lookup_days') (30). A deleted lookup
 * is simply asked of DC GIS again next time. Runs daily from the scheduler;
 * prints counts only, never an address.
 */
class PurgeAddressLookups extends Command
{
    protected $signature = 'address-lookups:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete address checker and Apply form lookups older than 30 days';

    public function handle(): int
    {
        $days = (int) config('retention.address_lookup_days', 30);
        $old = DB::table('address_lookups')->where('looked_up_at', '<', now()->subDays($days));
        $count = $old->count();

        if (! $this->option('dry-run') && $count > 0) {
            $old->delete();
        }

        $verb = $this->option('dry-run') ? 'Would delete' : 'Deleted';
        $this->info("{$verb} {$count} address lookup(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
