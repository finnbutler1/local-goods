<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrations;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * The audit log's migration (ADR 0056) will run on the live database: it only
 * adds one empty table, on SQLite and MySQL. No existing row or column changes.
 */
class AdminAuditMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;
    use SeedsOnAFixedDate;

    public function test_it_only_adds_one_empty_table(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->rollBackSince('database/migrations/2026_12_28_000001_create_admin_audit_events.php');
        $before = $this->everything();
        $this->assertArrayNotHasKey('admin_audit_events', $before);
        $this->assertNotEmpty($before['credit_ledger_entries']['rows']);

        $this->migrateAgain();

        $after = $this->everything();
        $this->assertSame(['id', 'occurred_at', 'action', 'actor_kind', 'actor_user_id', 'actor_role', 'subject_type', 'subject_id', 'district_id', 'details'],
            $after['admin_audit_events']['columns']);
        $this->assertSame([], $after['admin_audit_events']['rows']);
        $this->assertSame([], Schema::getForeignKeys('admin_audit_events'), 'Deleting an account never changes the log');
        unset($after['admin_audit_events']);
        $this->assertEquals($before, $after);
    }

    /** @return array<string, array{columns: list<string>, rows: list<array<string, mixed>>}> */
    private function everything(): array
    {
        $tables = array_diff(array_column(Schema::getTables(DB::getDriverName() === 'mysql' ? DB::getDatabaseName() : null), 'name'), ['migrations', ...self::MERCHANT_CHECK_TABLES, ...self::EMPLOYER_MONTH_TABLES, 'payroll_corrections']);

        return collect($tables)->sort()->mapWithKeys(fn ($t) => [$t => [
            'columns' => array_values(array_diff(Schema::getColumnListing($t), array_keys(self::LATER_COLUMNS))), // a later migration (OneTimeRulesMigrationSafetyTest)
            'rows' => DB::table($t)->when(Schema::hasColumn($t, 'id'), fn ($q) => $q->orderBy('id'))->get()->map(fn ($r) => array_diff_key((array) $r, self::LATER_COLUMNS))->all(),
        ]])->all();
    }
}
