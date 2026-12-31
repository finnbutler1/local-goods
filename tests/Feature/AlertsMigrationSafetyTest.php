<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrations;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * The alerts migration (ADR 0055) will run on the live database: it only adds
 * four empty tables, on SQLite and MySQL. No existing row or column changes.
 */
class AlertsMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;
    use SeedsOnAFixedDate;

    private const NEW = ['alert_emails', 'alert_problems', 'alert_state', 'app_errors'];

    public function test_it_only_adds_four_empty_tables(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->rollBackSince('database/migrations/2026_12_27_000001_add_alerts.php');
        $before = $this->everything();
        $this->assertSame([], array_intersect(self::NEW, array_keys($before)));
        $this->assertNotEmpty($before['credit_ledger_entries']['rows']);

        $this->migrateAgain();

        $after = $this->everything();
        foreach (self::NEW as $table) {
            $this->assertSame([], $after[$table]['rows'], $table);
            unset($after[$table]);
        }
        $this->assertEquals($before, $after);
    }

    public function test_the_database_allows_one_open_row_per_problem_and_one_email_per_key(): void
    {
        $problem = ['kind' => 'payments_blocked', 'level' => 'urgent', 'first_seen_at' => now(), 'last_seen_at' => now()];
        DB::table('alert_problems')->insert([$problem + ['open_key' => null], $problem + ['open_key' => null], $problem + ['open_key' => 'payments_blocked']]);
        $email = ['key' => 'summary:2026-12-28', 'kind' => 'summary', 'status' => 'sending', 'attempted_at' => now()];
        DB::table('alert_emails')->insert($email);

        foreach (['alert_problems' => $problem + ['open_key' => 'payments_blocked'], 'alert_emails' => $email] as $table => $row) {
            try {
                DB::table($table)->insert($row);
                $this->fail("{$table} took a second row");
            } catch (UniqueConstraintViolationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return array<string, array{columns: list<string>, rows: list<array<string, mixed>>}> */
    private function everything(): array
    {
        $tables = array_diff(array_column(Schema::getTables(DB::getDriverName() === 'mysql' ? DB::getDatabaseName() : null), 'name'), ['migrations', 'admin_audit_events', ...self::MERCHANT_CHECK_TABLES, ...self::EMPLOYER_MONTH_TABLES, 'payroll_corrections']);

        return collect($tables)->sort()->mapWithKeys(fn ($t) => [$t => [
            'columns' => array_values(array_diff(Schema::getColumnListing($t), array_keys(self::LATER_COLUMNS))), // a later migration (OneTimeRulesMigrationSafetyTest)
            'rows' => DB::table($t)->when(Schema::hasColumn($t, 'id'), fn ($q) => $q->orderBy('id'))->get()->map(fn ($r) => array_diff_key((array) $r, self::LATER_COLUMNS))->all(),
        ]])->all();
    }
}
