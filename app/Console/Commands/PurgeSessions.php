<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Deletes expired sessions kept on the server: those idle for longer than
 * config('session.lifetime') minutes, which can no longer sign anyone in.
 * Database sessions hold an IP address and browser string; file sessions are
 * deleted by their last write. With the cookie driver (the live site's
 * .ebextensions setting) the session is an encrypted cookie in the browser
 * and nothing is kept on the server. Laravel also removes some at random
 * during requests; this makes it certain. Runs daily from the scheduler;
 * prints a count only.
 */
class PurgeSessions extends Command
{
    protected $signature = 'sessions:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete expired session records kept on the server';

    public function handle(): int
    {
        $driver = (string) config('session.driver');
        $minutes = (int) config('session.lifetime');
        $cutoff = now()->subMinutes($minutes)->getTimestamp();

        if ($driver === 'database') {
            $old = DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))->where('last_activity', '<', $cutoff);
            $count = $old->count();
            if (! $this->option('dry-run') && $count > 0) {
                $old->delete();
            }
        } elseif ($driver === 'file') {
            $old = collect(File::isDirectory(config('session.files')) ? File::files(config('session.files')) : [])
                ->filter(fn ($file) => $file->getFilename() !== '.gitignore' && $file->getMTime() < $cutoff);
            $count = $old->count();
            if (! $this->option('dry-run')) {
                $old->each(fn ($file) => File::delete($file->getPathname()));
            }
        } else {
            $this->info("Sessions are not kept on the server (session driver: {$driver}): nothing to delete.");

            return self::SUCCESS;
        }

        $verb = $this->option('dry-run') ? 'Would delete' : 'Deleted';
        $this->info("{$verb} {$count} expired session record(s) (idle more than {$minutes} minutes).");

        return self::SUCCESS;
    }
}
