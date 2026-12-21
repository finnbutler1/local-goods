<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Deletes expired entries from the default cache store. The cache holds
 * rate-limit counters keyed to an IP address, an account, or (sign-in, with
 * no matching account) the typed email, and an expired entry otherwise stays until the
 * same key is used again. Live entries are never touched.
 *
 * Database store: expired rows in the cache and lock tables. File store (the
 * live site's .ebextensions setting): every file whose stored expiry time
 * (its first ten characters, as Laravel's FileStore writes it) has passed.
 * Any other store expires entries by itself. Runs daily from the scheduler;
 * prints counts only, never a key.
 */
class PurgeExpiredCache extends Command
{
    protected $signature = 'cache:purge-expired
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete expired cache entries (rate-limit counters included)';

    public function handle(): int
    {
        $store = (array) config('cache.stores.'.config('cache.default'));
        $now = now()->getTimestamp();

        if (($store['driver'] ?? null) === 'database') {
            $cache = DB::connection($store['connection'] ?? null)->table($store['table'] ?? 'cache')->where('expiration', '<=', $now);
            $locks = DB::connection($store['lock_connection'] ?? $store['connection'] ?? null)->table($store['lock_table'] ?? 'cache_locks')->where('expiration', '<=', $now);
            $counts = [$cache->count(), $locks->count()];
            if (! $this->option('dry-run')) {
                if ($counts[0] > 0) {
                    $cache->delete();
                }
                if ($counts[1] > 0) {
                    $locks->delete();
                }
            }
            $what = "{$counts[0]} expired cache row(s) and {$counts[1]} expired lock(s)";
        } elseif (($store['driver'] ?? null) === 'file') {
            $expired = collect(File::isDirectory($store['path'] ?? '') ? File::allFiles($store['path']) : [])
                ->filter(function ($file) use ($now) {
                    $expiry = (string) @file_get_contents($file->getPathname(), false, null, 0, 10);

                    return preg_match('/^\d{10}$/', $expiry) === 1 && (int) $expiry <= $now;
                });
            if (! $this->option('dry-run')) {
                $expired->each(fn ($file) => File::delete($file->getPathname()));
            }
            $what = $expired->count().' expired cache file(s)';
        } else {
            $this->info('This cache store expires entries by itself: nothing to delete.');

            return self::SUCCESS;
        }

        $verb = $this->option('dry-run') ? 'Would delete' : 'Deleted';
        $this->info("{$verb} {$what}.");

        return self::SUCCESS;
    }
}
