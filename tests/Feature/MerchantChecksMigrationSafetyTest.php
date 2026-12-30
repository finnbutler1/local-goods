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
 * The merchant checks' migration (ADR 0058) will run on the live database: it
 * only adds columns that may be empty and four empty tables, and changes no
 * row. On SQLite and MySQL.
 */
class MerchantChecksMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;
    use SeedsOnAFixedDate;

    private const MIGRATION = 'database/migrations/2026_12_30_000001_add_merchant_checks.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->rollBackSince(self::MIGRATION);
    }

    public function test_it_only_adds_and_no_row_changes(): void
    {
        $added = self::MERCHANT_CHECK_COLUMNS + ['pay_codes' => self::PAY_CODE_TIMINGS];
        [$columns, $rows] = [$this->columns(), $this->rows()];
        $this->assertNotEmpty($rows['merchants']);
        $this->assertNotEmpty($rows['merchant_applications']);
        $this->assertNotEmpty($rows['merchant_application_events']);

        $this->migrateAgainBeforeEmployerMonths();

        $after = $this->columns();
        $this->assertSame(self::MERCHANT_CHECK_TABLES, array_values(array_diff(array_keys($after), array_keys($columns))));
        foreach ($columns as $table => $names) {
            $this->assertSame([], array_diff($names, $after[$table]), "{$table}: no column gone");
            $this->assertEqualsCanonicalizing($added[$table] ?? [], array_values(array_diff($after[$table], $names)), $table);
        }
        $new = array_diff_key($this->rows(), $rows);
        $this->assertSame(array_fill_keys(self::MERCHANT_CHECK_TABLES, []), $new);
        foreach ($this->rows() as $table => $same) {
            foreach ($same as $i => $row) {
                $this->assertSame([], array_filter(array_intersect_key($row, array_flip($added[$table] ?? [])), fn ($v) => $v !== null), "{$table}: the new columns are empty");
                $this->assertEquals($rows[$table][$i], array_diff_key($row, array_flip($added[$table] ?? [])), $table);
            }
        }
        $this->artisan('ledger:check-solvency', ['--no-record' => true])->assertSuccessful();
    }

    /** MySQL keeps the steps done before one that failed: running it again finishes the rest. */
    public function test_run_again_after_half_of_it_finishes_the_rest(): void
    {
        $this->migrateAgain();
        $whole = $this->columns();
        Schema::drop('merchant_change_requests');
        Schema::table('merchants', fn ($table) => $table->dropColumn(['confirmed_at', 'left_at']));
        DB::table('migrations')->where('migration', basename(self::MIGRATION, '.php'))->delete();

        $this->migrateAgain();

        $this->assertEquals(array_map($this->sorted(...), $whole), array_map($this->sorted(...), $this->columns()));
    }

    public function test_a_shop_has_one_open_change_request_at_most(): void
    {
        $this->migrateAgain();
        [$one, $two] = DB::table('merchants')->orderBy('id')->limit(2)->pluck('id')->all();
        $ask = fn (int $merchant, string $status = 'requested') => DB::table('merchant_change_requests')->insert([
            'merchant_id' => $merchant, 'kind' => 'name', 'old_details' => '{}', 'new_details' => '{}', 'status' => $status]);
        $ask($one, 'declined');
        $ask($one, 'declined');
        $ask($one);
        $ask($two);

        $this->expectException(UniqueConstraintViolationException::class);
        $ask($one);
    }

    /** @param  list<string>  $names */
    private function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    /** @return array<string, list<string>> */
    private function columns(): array
    {
        $tables = array_column(Schema::getTables(DB::getDriverName() === 'mysql' ? DB::getDatabaseName() : null), 'name');
        sort($tables);

        return collect($tables)->reject(fn ($t) => $t === 'migrations')->mapWithKeys(fn ($t) => [$t => Schema::getColumnListing($t)])->all();
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        return collect(array_keys($this->columns()))->mapWithKeys(fn ($t) => [$t => DB::table($t)->when(Schema::hasColumn($t, 'id'), fn ($q) => $q->orderBy('id'))->get()
            ->map(fn ($r) => (array) $r)->all()])->all();
    }
}
