<?php

namespace App\Support;

use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;

/**
 * What the app's own database login may do (ADR 0064). The website and the
 * scheduler use lg_app, which only reads and writes rows. Tables are changed
 * by lg_migrate, which only a deploy with new migrations uses
 * (.platform/hooks/predeploy/01_database.sh).
 */
class DatabaseRights
{
    public const APP_LOGIN = 'lg_app';

    public const MIGRATE_LOGIN = 'lg_migrate';

    /** The one list of each login's rights: scripts/database-logins.php and CI give exactly these. */
    public const APP = ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];

    public const MIGRATE = [...self::APP, 'CREATE', 'ALTER', 'DROP', 'INDEX', 'REFERENCES'];

    private const CHANGES_TABLES = ['CREATE', 'ALTER', 'DROP'];

    /**
     * Which of CREATE, ALTER and DROP this process's login has, on any
     * database. Only reads the login's own grants, its roles' included.
     *
     * @return list<string>|null null when the app isn't on MySQL
     */
    public function tableChanges(): ?array
    {
        return self::have(self::CHANGES_TABLES);
    }

    /** Can this login run a migration? */
    public function canMigrate(): bool
    {
        return self::have(self::MIGRATE) === self::MIGRATE;
    }

    /**
     * @param  list<string>  $rights
     * @return list<string>|null those of $rights the login has
     */
    private static function have(array $rights): ?array
    {
        if (! DB::connection() instanceof MySqlConnection) {
            return null;
        }
        $role = (string) DB::scalar('SELECT CURRENT_ROLE()');
        $lines = DB::select('SHOW GRANTS FOR CURRENT_USER()'.($role === '' || $role === 'NONE' ? '' : ' USING '.$role));

        return self::among($rights, array_map(fn ($line) => (string) array_first((array) $line), $lines));
    }

    /**
     * @param  list<string>  $rights
     * @param  list<string>  $grants  the lines of SHOW GRANTS
     * @return list<string>
     */
    public static function among(array $rights, array $grants): array
    {
        $held = [];
        foreach ($grants as $line) {
            // A right "ON" a database or table. A role given to the login has no ON, and its rights are their own lines.
            if (preg_match('/^GRANT (.+?) ON \S+ TO /', $line, $found) === 1) {
                array_push($held, ...array_map('trim', explode(',', $found[1])));
            }
        }

        return in_array('ALL PRIVILEGES', $held, true) ? $rights : array_values(array_intersect($rights, $held));
    }
}
