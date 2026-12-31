<?php

namespace App\Console\Commands;

use App\Support\DatabaseRights;
use Illuminate\Console\Command;
use Throwable;

/**
 * For the deploy hook (ADR 0064): may the login it is about to migrate with
 * really change tables? Asked first, because MySQL can't undo half a
 * migration. Only reads. Says what is wrong in fixed words, never the error's
 * own: they can hold the server's address and the login.
 */
class CanMigrate extends Command
{
    /** MySQL's own error numbers. */
    private const LOCKED = 3118;

    private const WRONG_LOGIN = 1045;

    protected $signature = 'database:can-migrate';

    protected $description = 'For the deploy: may this database login change tables? (read-only)';

    public function handle(DatabaseRights $rights): int
    {
        try {
            $can = $rights->canMigrate();
        } catch (Throwable $e) {
            $this->error(match ((int) $e->getCode() ?: (int) (($e->errorInfo ?? [])[1] ?? 0)) {
                self::LOCKED => 'The migration login is locked. Run scripts/database-logins.sh unlock on the server, then deploy again.',
                self::WRONG_LOGIN => 'The migration login was refused: its password in Parameter Store is wrong, or the login doesn\'t exist.',
                default => 'The migration login could not connect.',
            });

            return self::FAILURE;
        }
        if (! $can) {
            $this->error('This database login may not change tables, so nothing was migrated.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
