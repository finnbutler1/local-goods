<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Deletes expired password reset links (their scrambled copies in
 * password_reset_tokens) once they are past config('auth.passwords.users.
 * expire') minutes (30; ADR 0047 step 10). A used one is already gone.
 * Prints a count only; --dry-run only counts. Like auth:clear-resets, with
 * a dry run for retention:preview.
 */
class PurgePasswordResets extends Command
{
    protected $signature = 'password-resets:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete expired password reset links';

    public function handle(): int
    {
        $minutes = (int) config('auth.passwords.users.expire', 30);
        $old = DB::table((string) config('auth.passwords.users.table', 'password_reset_tokens'))->where('created_at', '<', now()->subMinutes($minutes));
        $count = $old->count();

        if (! $this->option('dry-run') && $count > 0) {
            $old->delete();
        }

        $verb = $this->option('dry-run') ? 'Would delete' : 'Deleted';
        $this->info("{$verb} {$count} expired password reset link(s).");

        return self::SUCCESS;
    }
}
