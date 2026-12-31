<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;

/**
 * For the deploy hook (ADR 0064): are there migrations this database hasn't
 * had? Only reads. Exit code 0: none. 3: some. Anything else: couldn't tell,
 * and the deploy stops.
 */
class PendingMigrations extends Command
{
    public const SOME = 3;

    protected $signature = 'database:pending-migrations';

    protected $description = 'For the deploy: exit code 3 if there are new migrations, 0 if not (read-only)';

    public function handle(): int
    {
        /** @var Migrator $migrator */
        $migrator = app('migrator');
        $files = array_keys($migrator->getMigrationFiles([...$migrator->paths(), database_path('migrations')]));
        $new = $migrator->repositoryExists() ? array_diff($files, $migrator->getRepository()->getRan()) : $files;
        $this->line($new === [] ? 'No new migrations.' : 'New migrations: '.count($new).'.');

        return $new === [] ? self::SUCCESS : self::SOME;
    }
}
