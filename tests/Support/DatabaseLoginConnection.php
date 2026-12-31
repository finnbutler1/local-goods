<?php

namespace Tests\Support;

use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Database\Console\WipeCommand;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\MySqlConnection;
use PDO;

/**
 * The tests on MySQL run as lg_app, like the live site (ADR 0064): a feature
 * that needs more rights fails here. Only a migration, or a test changing a
 * table itself, goes through the login that may, lg_migrate
 * (DB_TEST_SETUP_USERNAME). The app's own code never does, whoever calls it.
 */
class DatabaseLoginConnection extends MySqlConnection
{
    private static ?PDO $setup = null;

    public static function isOn(): bool
    {
        return (string) getenv('DB_TEST_SETUP_USERNAME') !== '';
    }

    /** @param array<string, mixed> $config */
    public static function asSetup(array $config): array
    {
        return self::isOn() ? ['username' => getenv('DB_TEST_SETUP_USERNAME'), 'password' => getenv('DB_TEST_SETUP_PASSWORD')] + $config : $config;
    }

    public function statement($query, $bindings = [])
    {
        if (preg_match('/^\s*set foreign_key_checks/i', $query) === 1) {
            self::$setup?->exec($query);

            return parent::statement($query, $bindings);
        }
        if (! self::isOn() || preg_match('/^\s*(create|alter|drop|truncate|rename)\s/i', $query) !== 1 || ! self::isSetup()) {
            return parent::statement($query, $bindings);
        }

        $app = $this->getPdo();
        // MySQL ends the transaction when a table changes; on two connections it has to be done by hand.
        $app->inTransaction() && $app->commit();
        $checks = $app->query('select @@foreign_key_checks')->fetchColumn();
        self::$setup ??= (new MySqlConnector)->connect(self::asSetup($this->config));
        self::$setup->exec('use `'.$this->getDatabaseName().'`');
        self::$setup->exec('set foreign_key_checks = '.$checks);
        $this->pdo = self::$setup;
        try {
            return parent::statement($query, $bindings);
        } finally {
            $this->pdo = $app;
        }
    }

    /** A migration, or a line written in a test. */
    private static function isSetup(): bool
    {
        $root = dirname(__DIR__, 2);
        $direct = null;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (in_array($frame['class'] ?? '', [Migrator::class, WipeCommand::class, DatabaseMigrationRepository::class], true)) {
                return true;
            }
            $file = $frame['file'] ?? '';
            if ($file !== __FILE__ && str_starts_with($file, $root) && ! str_starts_with($file, $root.'/vendor/')) {
                $direct ??= str_starts_with($file, $root.'/tests/');
            }
        }

        return $direct === true;
    }
}
