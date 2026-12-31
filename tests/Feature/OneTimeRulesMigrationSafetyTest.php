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
 * The one-time rules' migration (ADR 0057) will run on the live database: it
 * adds one worked-out column and three unique rules, changes no row, and
 * stops before changing anything when a repeat is already there. On SQLite
 * and MySQL.
 */
class OneTimeRulesMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;
    use SeedsOnAFixedDate;

    private const MIGRATION = 'database/migrations/2026_12_29_000001_add_one_time_ledger_rules.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->rollBackSince(self::MIGRATION);
    }

    public function test_it_only_adds_one_column_and_three_rules_and_no_row_changes(): void
    {
        [$shape, $rows] = [$this->shape(), $this->rows()];
        $this->assertNotEmpty($rows['credit_ledger_entries']);

        $this->migrateAgain();

        $after = $this->shape();
        $this->assertSame(['once_ref'], array_values(array_diff($after['credit_ledger_entries']['columns'], $shape['credit_ledger_entries']['columns'])));
        $this->assertSame(['type,once_ref unique'], array_values(array_diff($after['credit_ledger_entries']['indexes'], $shape['credit_ledger_entries']['indexes'])));
        $this->assertEqualsCanonicalizing(['stripe_transfer_id unique', 'idempotency_key unique'], array_values(array_diff($after['merchant_payouts']['indexes'], $shape['merchant_payouts']['indexes'])));
        foreach ($shape as $table => $parts) {
            $this->assertSame([], array_diff($parts['columns'], $after[$table]['columns']), "{$table}: no column gone");
            $this->assertSame([], array_diff($parts['indexes'], $after[$table]['indexes']), "{$table}: no index gone");
        }
        $this->assertEquals($rows, $this->rows());
        $this->artisan('ledger:check-solvency', ['--no-record' => true])->assertSuccessful();
    }

    public function test_a_repeat_already_there_stops_it_before_anything_changes(): void
    {
        $line = (array) DB::table('credit_ledger_entries')->where('type', 'merchant_earned')->orderBy('id')->first();
        $copy = DB::table('credit_ledger_entries')->insertGetId(array_diff_key($line, ['id' => 1]));
        $payout = (array) DB::table('merchant_payouts')->orderBy('id')->first();
        $sent = fn () => DB::table('merchant_payouts')->insertGetId(['stripe_transfer_id' => 'tr_example_1'] + array_diff_key($payout, ['id' => 1]));
        $payouts = [$sent(), $sent()];
        $shape = $this->shape();

        try {
            $this->artisan('migrate')->run();
            $this->fail('It must stop.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Nothing was changed.', $e->getMessage());
            $this->assertStringContainsString('merchant_earned: 1', $e->getMessage());
            $this->assertStringContainsString('payouts sharing one stripe_transfer_id: 1', $e->getMessage());
            $this->assertStringNotContainsString('tr_example_1', $e->getMessage());
        }
        $this->assertEquals($shape, $this->shape());
        $this->assertFalse(DB::table('migrations')->where('migration', basename(self::MIGRATION, '.php'))->exists());

        DB::table('credit_ledger_entries')->where('id', $copy)->delete();
        DB::table('merchant_payouts')->whereIn('id', $payouts)->delete();
        $this->migrateAgain();
        $this->assertTrue(Schema::hasColumn('credit_ledger_entries', 'once_ref'));
    }

    /** MySQL keeps the steps done before one that failed: running it again finishes the rest. */
    public function test_run_again_after_half_of_it_finishes_the_rest(): void
    {
        $this->migrateAgain();
        $whole = $this->shape();
        Schema::table('merchant_payouts', fn ($table) => $table->dropUnique(['idempotency_key']));
        DB::table('migrations')->where('migration', basename(self::MIGRATION, '.php'))->delete();

        $this->migrateAgain();

        $this->assertEquals($whole, $this->shape());
    }

    /** @return list<string> */
    private function tables(): array
    {
        $tables = array_column(Schema::getTables(DB::getDriverName() === 'mysql' ? DB::getDatabaseName() : null), 'name');
        sort($tables);

        return array_values(array_diff($tables, ['migrations', ...self::MERCHANT_CHECK_TABLES, ...self::EMPLOYER_MONTH_TABLES, 'payroll_corrections']));
    }

    /** @return array<string, array{columns: list<string>, indexes: list<string>}> */
    private function shape(): array
    {
        return collect($this->tables())->mapWithKeys(fn ($t) => [$t => [
            'columns' => Schema::getColumnListing($t),
            'indexes' => collect(Schema::getIndexes($t))->map(fn ($i) => implode(',', $i['columns']).($i['unique'] ? ' unique' : ''))->sort()->values()->all(),
        ]])->all();
    }

    /** Every row, without the new column. @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        return collect($this->tables())->mapWithKeys(fn ($t) => [$t => DB::table($t)->when(Schema::hasColumn($t, 'id'), fn ($q) => $q->orderBy('id'))->get()
            ->map(fn ($r) => array_diff_key((array) $r, self::LATER_COLUMNS))->all()])->all();
    }
}
