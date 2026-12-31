<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrations;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/** Payroll and tax records (ADR 0065) will run on the live database: four empty columns and one empty table, nothing else, and safe to run twice. On SQLite and MySQL. */
class PayrollTaxMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;
    use SeedsOnAFixedDate;

    private const FILE = 'database/migrations/2027_01_04_000001_add_payroll_tax_records.php';

    public function test_it_only_adds_empty_columns_and_one_empty_table_and_can_run_again(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->rollBackSince(self::FILE);
        [$columns, $rows] = [$this->columns(), $this->rows()];
        foreach (array_keys(self::PAYROLL_TAX_COLUMNS) as $table) {
            $this->assertNotEmpty($rows[$table], $table);
        }

        $this->migrateAgain();
        (require base_path(self::FILE))->up();   // as after a run that stopped halfway

        $now = $this->columns();
        $this->assertEqualsCanonicalizing([...array_keys($columns), 'payroll_corrections'], array_keys($now));
        foreach ($columns as $table => $names) {
            $this->assertEqualsCanonicalizing([...$names, ...self::PAYROLL_TAX_COLUMNS[$table] ?? []], $now[$table], $table);
        }

        $after = $this->rows();
        $this->assertSame([], $after['payroll_corrections']);
        unset($after['payroll_corrections']);
        foreach (self::PAYROLL_TAX_COLUMNS as $table => $names) {
            foreach ($after[$table] as $i => $row) {
                $this->assertSame([], array_filter(array_intersect_key($row, array_flip($names)), fn ($v) => $v !== null), "{$table}: nothing is filled in for older rows");
                $after[$table][$i] = array_diff_key($row, array_flip($names));
            }
        }
        $this->assertEquals($rows, $after);
    }

    /** @return array<string, list<string>> */
    private function columns(): array
    {
        $tables = array_column(Schema::getTables(DB::getDriverName() === 'mysql' ? DB::getDatabaseName() : null), 'name');

        return collect($tables)->reject(fn ($t) => $t === 'migrations')->mapWithKeys(fn ($t) => [$t => Schema::getColumnListing($t)])->all();
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        return collect(array_keys($this->columns()))->mapWithKeys(fn ($t) => [$t => DB::table($t)->when(Schema::hasColumn($t, 'id'), fn ($q) => $q->orderBy('id'))->get()
            ->map(fn ($row) => (array) $row)->all()])->all();
    }
}
