<?php

namespace Tests\Concerns;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Testing\Fakes\Fake;
use PDO;
use RuntimeException;
use Tests\Support\DatabaseLoginConnection;

/**
 * Loads the demo data once per seed date and lets every test share it (ADR 0054).
 *
 * $this->seed(DatabaseSeeder::class) used to build the whole demo again for each test. Now the
 * first tests that ask for a date still do, and after that the test is moved to a second database
 * that already holds the data for that date, inside a transaction that is undone when it ends,
 * exactly like RefreshDatabase does with the empty one.
 *
 * Only a test that would get the same data shares it. Anything else (a changed setting, a fake
 * event or queue, a row already written, another connection, tests of the seeder itself) loads
 * the data for real. The shared data is compared with its first copy at the end of the run, and
 * a difference fails the run.
 */
trait LoadsDemoDataOnce
{
    /** A date asked for fewer times than this is loaded for real: building a shared copy costs more. */
    private const SHARE_FROM = 3;

    /** Tests of the demo seed and Reset demo: they must run the real thing every time. */
    private const ALWAYS_LOADS = [
        'DemoSeedTest', 'DemoSeedSolvencyTest', 'SeedDemoIfEmptyTest', 'ResetDemoTest', 'MerchantFeeSeedTest',
        'LiveSeedOneDistrictTest', 'DemoMachineryWorldTest', 'SandboxTemplateTest', 'SalesTaxDemoTest',
        'CorrectionsDemoTest', 'DistrictsDemoTest',
    ];

    /** @var array<string, int> how often each date was asked for */
    private static array $demoAsked = [];

    /** @var array<string, array{pdo: ?PDO, name: ?string, print: string}> the shared copies, by date */
    private static array $demoCopies = [];

    /** @var ?array<string, mixed> how to reach the MySQL server once the app is gone */
    private static ?array $demoServer = null;

    private static bool $demoSharingOff = false;

    private static bool $demoShutdownCheck = false;

    /** @var ?array<string, mixed> the settings this test's app started with */
    private ?array $demoBootConfig = null;

    private ?string $demoInUse = null;

    /** Before the app starts: a test that rebuilds the database itself must be alone on the server. */
    protected function leaveDemoDataBeforeRebuild(): void
    {
        if (self::$demoCopies !== [] && isset(class_uses_recursive(static::class)[DatabaseMigrations::class])) {
            self::closeDemoCopies();
        }
    }

    protected function rememberBootConfig(): void
    {
        $this->demoBootConfig = config()->all();
        $this->demoInUse = null;
        if (self::$demoCopies !== []) {
            $this->listOnlyThisDatabase(DB::connection());
        }
    }

    /** Before the rollback: a copy whose transaction was ended by the test can't be trusted any more. */
    protected function checkDemoTransaction(): void
    {
        if ($this->demoInUse !== null && $this->app !== null) {
            if (! DB::connection($this->demoBootConfig['database']['default'])->getPdo()->inTransaction()) {
                self::dropDemoCopy($this->demoInUse);
            }
        }
        $this->demoInUse = null;
        $this->demoBootConfig = null;
    }

    public function seed($class = DatabaseSeeder::class)
    {
        $key = $class === DatabaseSeeder::class ? $this->demoDate() : null;
        if ($key === null) {
            return parent::seed($class);
        }

        self::$demoAsked[$key] = (self::$demoAsked[$key] ?? 0) + 1;
        if (! isset(self::$demoCopies[$key]) && self::$demoAsked[$key] < self::SHARE_FROM) {
            return parent::seed($class);
        }

        $connection = DB::connection();
        $this->withoutConnectionEvents($connection, fn () => $connection->rollBack(0));
        try {
            isset(self::$demoCopies[$key]) ? $this->moveTo($connection, self::$demoCopies[$key]) : $this->buildDemoCopy($connection, $key);
        } catch (QueryException $e) {
            if (self::$demoServer === null || ! str_contains(strtolower($e->getSql()), 'create database')) {
                throw $e;
            }
            // This MySQL user may not create databases: load the data for each test, as before.
            self::$demoSharingOff = true;
            $this->withoutConnectionEvents($connection, fn () => $connection->beginTransaction());

            return parent::seed($class);
        }
        $this->withoutConnectionEvents($connection, fn () => $connection->beginTransaction());
        // As after a real load: a second seed() in the same test loads on top of the first.
        $connection->recordsHaveBeenModified();
        $this->demoInUse = $key;

        return $this;
    }

    protected function usesSharedDemoData(): bool
    {
        return $this->demoInUse !== null;
    }

    /** The date this test's demo data is for, or null when it must be loaded for real. */
    private function demoDate(): ?string
    {
        $connection = DB::connection();
        $shares = ! self::$demoSharingOff
            && isset(class_uses_recursive(static::class)[RefreshDatabase::class])
            && ! in_array(class_basename(static::class), self::ALWAYS_LOADS, true)
            && ($connection instanceof MySqlConnection || $connection->getDatabaseName() === ':memory:')
            && $connection->transactionLevel() === 1
            && ! $connection->hasModifiedRecords()
            && config()->all() === $this->demoBootConfig
            && ! app('events') instanceof Fake
            && ! app('queue') instanceof Fake;

        if (! $shares) {
            return null;
        }

        // A test on the real clock gets data at most an hour old, and never yesterday's.
        return Carbon::hasTestNow()
            ? 'fixed '.now()->utc()->format('Y-m-d H:i:s.u')
            : 'today '.now(DatabaseSeeder::TIMEZONE)->format('Y-m-d H');
    }

    private function buildDemoCopy(Connection $connection, string $key): void
    {
        $copy = ['pdo' => null, 'name' => null, 'print' => ''];
        if ($connection instanceof MySqlConnection) {
            self::$demoServer = DatabaseLoginConnection::asSetup($connection->getConfig());
            $copy['name'] = $connection->getConfig('database').'_demo_'.bin2hex(random_bytes(4));
            $connection->statement("create database `{$copy['name']}` character set utf8mb4 collate utf8mb4_unicode_ci");
        } else {
            config(['database.connections.demo_copy' => $connection->getConfig()]);
            $copy['pdo'] = DB::connection('demo_copy')->getPdo();
            DB::purge('demo_copy');
            config()->offsetUnset('database.connections.demo_copy');
        }
        self::$demoCopies[$key] = $copy;
        $this->checkDemoCopiesAtTheEnd();

        try {
            $this->fillDemoCopy($connection, $copy);
        } catch (\Throwable $e) {
            // Never leave a half-built copy for the next test.
            self::dropDemoCopy($key);
            throw $e;
        }
        self::$demoCopies[$key]['print'] = self::demoPrint($connection->getPdo(), $copy['name']);
    }

    /** @param array{pdo: ?PDO, name: ?string, print: string} $copy */
    private function fillDemoCopy(Connection $connection, array $copy): void
    {
        $this->moveTo($connection, $copy);
        // The empty database is always built on the real clock; so is this one, before the test's date applies.
        $clock = Carbon::getTestNow();
        Carbon::setTestNow();
        $this->artisan('migrate', ['--force' => true])->run();
        Carbon::setTestNow($clock);
        $this->idsStartHigh($connection);
        parent::seed(DatabaseSeeder::class);
        $this->app[Kernel::class]->setArtisan(null);
    }

    /** @param array{pdo: ?PDO, name: ?string, print: string} $copy */
    private function moveTo(Connection $connection, array $copy): void
    {
        if ($copy['pdo'] !== null) {
            $connection->setPdo($copy['pdo']);

            return;
        }
        $connection->getPdo()->exec("use `{$copy['name']}`");
        $connection->setDatabaseName($copy['name']);
        config(['database.connections.'.$connection->getName().'.database' => $copy['name']]);
        $this->listOnlyThisDatabase($connection);
    }

    /**
     * Every table's ids start at their own high number. Loading for each test used to push MySQL's
     * ids up all the time; a copy that began at 1 would let a test that assumes id 1 pass.
     */
    private function idsStartHigh(Connection $connection): void
    {
        $mysql = $connection instanceof MySqlConnection;
        $tables = $mysql
            // From the column, not information_schema.tables' own auto_increment, which MySQL keeps out of date.
            ? collect($connection->select("select table_name as name from information_schema.columns where table_schema = ? and extra like '%auto_increment%' order by table_name",
                [$connection->getDatabaseName()]))->pluck('name')
            : $connection->table('sqlite_master')->where('type', 'table')->where('sql', 'like', '%autoincrement%')->orderBy('name')->pluck('name');

        foreach ($tables->values() as $i => $table) {
            $next = 70001 + 997 * $i;
            if ($mysql) {
                $connection->statement("alter table `{$table}` auto_increment = {$next}");
            } else {
                $connection->table('sqlite_sequence')->where('name', $table)->delete();
                $connection->table('sqlite_sequence')->insert(['name' => $table, 'seq' => $next - 1]);
            }
        }
    }

    /** MySQL lists the tables of every database on the server; tests mean the one they run on. */
    private function listOnlyThisDatabase(Connection $connection): void
    {
        if (! $connection instanceof MySqlConnection) {
            return;
        }
        $connection->setSchemaGrammar(new class($connection) extends MySqlGrammar
        {
            public function compileTables($schema)
            {
                return parent::compileTables($schema ?? [$this->connection->getDatabaseName()]);
            }
        });
    }

    private function withoutConnectionEvents(Connection $connection, callable $callback): void
    {
        $dispatcher = $connection->getEventDispatcher();
        $connection->unsetEventDispatcher();
        try {
            $callback();
        } finally {
            $connection->setEventDispatcher($dispatcher);
        }
    }

    /** A short summary of every row, to see whether anything changed. */
    private static function demoPrint(PDO $pdo, ?string $mysqlName): string
    {
        $prints = [];
        if ($mysqlName !== null) {
            $tables = $pdo->query("select table_name from information_schema.tables where table_schema = '{$mysqlName}' order by table_name")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tables as $table) {
                $prints[$table] = $pdo->query("checksum table `{$mysqlName}`.`{$table}`")->fetch(PDO::FETCH_NUM)[1];
            }
        } else {
            $tables = $pdo->query("select name from sqlite_master where type = 'table' order by name")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tables as $table) {
                $prints[$table] = hash('xxh128', serialize($pdo->query("select * from \"{$table}\"")->fetchAll(PDO::FETCH_NUM)));
            }
        }

        return json_encode($prints, JSON_THROW_ON_ERROR);
    }

    private function checkDemoCopiesAtTheEnd(): void
    {
        if (self::$demoShutdownCheck) {
            return;
        }
        self::$demoShutdownCheck = true;
        $process = getmypid();
        register_shutdown_function(static function () use ($process): void {
            if (getmypid() !== $process) {
                return;
            }
            try {
                self::closeDemoCopies();
            } catch (\Throwable $e) {
                fwrite(STDERR, "\n{$e->getMessage()}\n");
                exit(1);
            }
        });
    }

    /** Checks that no test left a mark on the shared data, then removes it. */
    private static function closeDemoCopies(): void
    {
        $changed = [];
        foreach (self::$demoCopies as $key => $copy) {
            $pdo = $copy['pdo'] ?? self::demoServer();
            $was = $copy['print'] === '' ? [] : json_decode($copy['print'], true);
            $is = $copy['print'] === '' ? [] : json_decode(self::demoPrint($pdo, $copy['name']), true);
            if ($was !== $is) {
                $changed[] = $key.': '.implode(', ', array_keys(array_diff_assoc($is, $was) + array_diff_assoc($was, $is)));
            }
            self::dropDemoCopy($key);
        }
        if ($changed !== []) {
            throw new RuntimeException('A test changed the shared demo data for good (ADR 0054). '.implode('; ', $changed));
        }
    }

    private static function dropDemoCopy(string $key): void
    {
        $name = self::$demoCopies[$key]['name'];
        unset(self::$demoCopies[$key]);
        if ($name !== null) {
            self::demoServer()->exec("drop database if exists `{$name}`");
        }
    }

    private static function demoServer(): PDO
    {
        $c = self::$demoServer;

        return new PDO("mysql:host={$c['host']};port={$c['port']}", $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION] + ($c['options'] ?? []));
    }
}
