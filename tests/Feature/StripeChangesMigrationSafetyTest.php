<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\RollsBackMigrations;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * The ADR 0051 migration runs on the live RDS database. It only adds: four
 * empty tables and two empty ledger columns. This compares every table,
 * column (with its type), index, foreign key and row before and after, on
 * SQLite and in the MySQL job, and checks what each new foreign key does when
 * the row it points at is deleted.
 */
class StripeChangesMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use MakesStripeChanges;
    use RollsBackMigrations;
    use SeedsOnAFixedDate;

    private const MIGRATION = 'database/migrations/2026_12_23_000001_add_stripe_changes.php';

    private const LEDGER_COLUMNS = ['stripe_movement_id', 'stripe_shortfall_settlement_id'];

    public function test_it_only_adds_and_no_row_or_balance_changes(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->rollBackSince(self::MIGRATION);
        $this->assertFalse(Schema::hasTable('stripe_changes'));
        [$tables, $before, $rows] = [$this->tables(), $this->shape(), $this->allRows()];

        $this->migrateAgainBeforePaymentLimits();

        $this->assertEqualsCanonicalizing([...$tables, ...self::STRIPE_CHANGE_TABLES], $this->tables(), 'Four new tables, none gone');
        $after = $this->shape();
        foreach ($tables as $table) {
            foreach (['columns', 'indexes', 'foreign'] as $part) {
                $added = array_diff_key($after[$table][$part], $before[$table][$part]);
                $this->assertSame($before[$table][$part], array_intersect_key($after[$table][$part], $before[$table][$part]), "{$table}: no existing {$part} changes or goes");
                if ($table !== 'credit_ledger_entries') {
                    $this->assertSame([], $added, "{$table}: nothing added");
                } elseif ($part === 'columns') {
                    $this->assertSame(self::LEDGER_COLUMNS, array_keys($added));
                    $this->assertSame([true, true], array_column($added, 'nullable'));
                }
            }
        }

        $now = $this->allRows();
        $now['credit_ledger_entries'] = array_map(function ($row) {
            $this->assertNull($row['stripe_movement_id']);
            $this->assertNull($row['stripe_shortfall_settlement_id']);

            return array_diff_key($row, array_flip(self::LEDGER_COLUMNS));
        }, $now['credit_ledger_entries']);
        foreach (self::STRIPE_CHANGE_TABLES as $table) {
            $this->assertSame([], $now[$table], "{$table} starts empty");
            unset($now[$table]);
        }
        $this->assertEquals($rows, $now, 'Every existing row is the same');
        $this->artisan('ledger:check-solvency', ['--no-record' => true])->assertSuccessful();
    }

    public function test_what_every_new_foreign_key_does_on_delete(): void
    {
        $this->assertSame([
            'credit_ledger_entries.stripe_movement_id' => 'refuse',
            'credit_ledger_entries.stripe_shortfall_settlement_id' => 'refuse',
            'money_checks.solvency_check_id' => 'set null',
            'stripe_changes.bid_program_fee_payment_id' => 'refuse',
            'stripe_changes.credit_purchase_id' => 'refuse',
            'stripe_changes.merchant_payout_id' => 'refuse',
            'stripe_changes.operating_sweep_id' => 'refuse',
            'stripe_movements.recorded_by_user_id' => 'set null',
            'stripe_movements.stripe_change_id' => 'refuse',
            'stripe_shortfall_settlements.decided_by_user_id' => 'set null',
            'stripe_shortfall_settlements.stripe_change_id' => 'refuse',
        ], collect([...self::STRIPE_CHANGE_TABLES, 'credit_ledger_entries'])
            ->flatMap(fn ($table) => collect(Schema::getForeignKeys($table))
                ->filter(fn ($key) => $table !== 'credit_ledger_entries' || in_array($key['columns'][0], self::LEDGER_COLUMNS, true))
                ->mapWithKeys(fn ($key) => [$table.'.'.$key['columns'][0] => in_array($key['on_delete'], ['no action', 'restrict'], true) ? 'refuse' : $key['on_delete']]))
            ->sortKeys()->all(), 'A new link: decide what a delete does, and add its path to StripeChangesDeletionTest');
    }

    /** @return list<string> */
    private function tables(): array
    {
        return array_values(array_diff(array_column(Schema::getTables(DB::connection()->getDriverName() === 'mysql' ? DB::getDatabaseName() : null), 'name'), ['migrations', 'payout_repayments', 'form_submissions', 'payment_limit_changes', 'alert_emails', 'alert_problems', 'app_errors', 'alert_state', 'admin_audit_events', ...self::MERCHANT_CHECK_TABLES, ...self::EMPLOYER_MONTH_TABLES, 'payroll_corrections'])); // the second: a later migration (PayoutRepaymentsMigrationSafetyTest)
    }

    /** @return array<string, array{columns: array, indexes: array, foreign: array}> */
    private function shape(): array
    {
        return collect($this->tables())->mapWithKeys(fn ($t) => [$t => [
            'columns' => collect(Schema::getColumns($t))->keyBy('name')->map(fn ($c) => ['type' => $c['type'], 'nullable' => $c['nullable'], 'default' => $c['default'], 'collation' => $c['collation']])->all(),
            'indexes' => collect(Schema::getIndexes($t))->keyBy('name')->map(fn ($i) => [$i['columns'], $i['unique'], $i['primary']])->sortKeys()->all(),
            'foreign' => collect(Schema::getForeignKeys($t))->keyBy(fn ($k) => $k['columns'][0])->map(fn ($k) => [$k['foreign_table'], $k['on_delete'], $k['on_update']])->sortKeys()->all(),
        ]])->all();
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function allRows(): array
    {
        return collect($this->tables())->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()->map(fn ($r) => (array) $r)->sortBy(fn ($r) => json_encode($r))->values()->all()])->all();
    }
}
