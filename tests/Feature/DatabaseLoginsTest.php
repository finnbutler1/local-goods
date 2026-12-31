<?php

namespace Tests\Feature;

use App\Enums\AlertKind;
use App\Enums\Role;
use App\Models\AlertProblem;
use App\Services\Alerts\AlertProblems;
use App\Services\Alerts\AlertState;
use App\Support\DatabaseRights;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\Attributes\OnlyOnMysql;
use Tests\Support\DatabaseLoginConnection;
use Tests\TestCase;

/**
 * The app's own database login reads and writes rows and nothing else; only a
 * migration changes tables, as its own login (ADR 0064).
 */
class DatabaseLoginsTest extends TestCase
{
    use RefreshDatabase;

    public static function grants(): array
    {
        $usage = 'GRANT USAGE ON *.* TO `lg_app`@`%`';

        return [
            'the app\'s login' => [[$usage, 'GRANT SELECT, INSERT, UPDATE, DELETE ON `local\_goods`.* TO `lg_app`@`%`'], [], false],
            'the migration login' => [[$usage, 'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, REFERENCES, INDEX, ALTER ON `local\_goods`.* TO `lg_migrate`@`%`'], ['CREATE', 'ALTER', 'DROP'], true],
            'everything' => [['GRANT ALL PRIVILEGES ON *.* TO `root`@`localhost` WITH GRANT OPTION'], ['CREATE', 'ALTER', 'DROP'], true],
            'everything on one database' => [[$usage, 'GRANT ALL PRIVILEGES ON `local_goods`.* TO `x`@`%`'], ['CREATE', 'ALTER', 'DROP'], true],
            'only one of them' => [[$usage, 'GRANT SELECT, DROP ON `local_goods`.* TO `x`@`%`'], ['DROP'], false],
            'one table' => [['GRANT SELECT, ALTER ON `local_goods`.`users` TO `x`@`%`'], ['ALTER'], false],
            'rights with a similar name' => [['GRANT CREATE USER, CREATE ROLE, DROP ROLE, CREATE TEMPORARY TABLES, CREATE VIEW, ALTER ROUTINE ON *.* TO `x`@`%`'], [], false],
            'a role alone' => [['GRANT `create_drop_alter`@`%` TO `x`@`%`'], [], false],
            'rights over other rights' => [['GRANT ROLE_ADMIN,SESSION_VARIABLES_ADMIN ON *.* TO `x`@`%`'], [], false],
        ];
    }

    #[DataProvider('grants')]
    public function test_what_a_login_may_do_is_read_from_its_grants(array $lines, array $changes, bool $canMigrate): void
    {
        $this->assertSame($changes, DatabaseRights::among(['CREATE', 'ALTER', 'DROP'], $lines));
        $this->assertSame($canMigrate, DatabaseRights::among(DatabaseRights::MIGRATE, $lines) === DatabaseRights::MIGRATE);
    }

    private function loginMay(?array $changes): void
    {
        $this->instance(DatabaseRights::class, new class($changes) extends DatabaseRights
        {
            public function __construct(private ?array $changes) {}

            public function tableChanges(): ?array
            {
                return $this->changes;
            }
        });
    }

    public function test_the_alert_opens_only_when_a_strong_login_follows_the_limited_one(): void
    {
        $open = function (?array $changes) {
            $this->loginMay($changes);
            $this->app->forgetScopedInstances();   // a new run of the scheduler
            app(AlertProblems::class)->update();

            return AlertProblem::open()->where('kind', AlertKind::DatabaseLoginTooStrong)->whereNull('clear_since')->count();
        };
        AlertState::set(AlertState::LIMITED_LOGIN_SINCE, null);
        $strong = ['CREATE', 'ALTER', 'DROP'];

        $this->assertSame(0, $open($strong), 'Before the switch it is no news.');
        $this->assertSame(0, $open(null), 'Not on MySQL');
        $this->assertNull(AlertState::get(AlertState::LIMITED_LOGIN_SINCE));
        $this->assertSame(0, $open([]), 'On the limited login');
        $this->assertNotNull(AlertState::get(AlertState::LIMITED_LOGIN_SINCE));
        $this->assertSame(1, $open($strong), 'Back on the strong one');
        $this->assertSame(1, $open(['DROP']), 'One of the three is enough');
        $this->assertSame(0, $open([]), 'And on the limited one again');
    }

    public function test_the_alerts_page_says_what_the_login_may_do(): void
    {
        $admin = $this->signIn(Role::PlatformAdmin);
        foreach (['can' => ['DROP'], "can't" => []] as $word => $changes) {
            $this->loginMay($changes);
            $this->actingAs($admin)->get(route('admin.alerts'))->assertOk()->assertSeeTextInOrder(['Its login', $word, 'create, change or drop tables.'])->assertSee("<strong>{$word}</strong>", false);
        }
    }

    public function test_pending_migrations_are_told_by_the_exit_code(): void
    {
        $this->artisan('database:pending-migrations')->expectsOutput('No new migrations.')->assertExitCode(0);
        DB::table('migrations')->orderByDesc('id')->limit(1)->delete();
        $this->artisan('database:pending-migrations')->expectsOutput('New migrations: 1.')->assertExitCode(3);
    }

    /** The app never changes a table, so its login never needs to. Tests can't show it for code they don't reach. */
    public function test_nothing_in_the_app_changes_a_table(): void
    {
        $found = [];
        foreach ((new Finder)->files()->name('*.php')->in([app_path(), base_path('routes'), database_path('seeders')]) as $file) {
            if (preg_match('/Schema::(?!hasColumn|hasTable|getColumnListing)\w+|->truncate\(|::truncate\(|[\'"`]\s*(create|alter|drop|truncate|rename)\s+(table|index|database|view|trigger)\b/i', $file->getContents(), $what) === 1) {
                $found[] = $file->getRelativePathname().': '.trim($what[0]);
            }
        }
        $this->assertSame([], $found, 'lg_app may only read and write rows. A table changes in a migration.');
    }

    /** What the whole MySQL run rests on: the tests really run without those rights. */
    #[OnlyOnMysql]
    public function test_these_tests_run_as_a_login_that_cant_change_tables(): void
    {
        $this->assertTrue(DatabaseLoginConnection::isOn(), 'DB_TEST_SETUP_USERNAME is not set: see "How to run tests" in CLAUDE.md.');
        $this->assertSame([], app(DatabaseRights::class)->tableChanges());
        $this->artisan('database:can-migrate')->expectsOutput('This database login may not change tables, so nothing was migrated.')->assertFailed();

        // Straight to the connection, as nothing in between could help it.
        foreach (['create table lg_x (id int)', 'alter table users add column lg_x int', 'drop table users', 'truncate table users', 'create index lg_x on users (name)'] as $sql) {
            try {
                DB::connection()->getPdo()->exec($sql);
                $this->fail("Allowed: {$sql}");
            } catch (\PDOException $e) {
                $this->assertSame(1142, $e->errorInfo[1], $sql);
            }
        }
        $this->assertTrue(Schema::hasTable('users'));
    }
}
