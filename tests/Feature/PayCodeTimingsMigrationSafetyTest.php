<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Merchant;
use App\Services\PayCodes;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrations;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/** The pay code timings (ADR 0059) will run on the live database: three empty columns on pay_codes, and nothing else. On SQLite and MySQL. */
class PayCodeTimingsMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;
    use SeedsOnAFixedDate;

    public function test_it_only_adds_three_empty_columns(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        app(PayCodes::class)->issue(Employee::orderBy('id')->firstOrFail(), Merchant::where('name', 'Farragut Grind')->firstOrFail(), 850);
        $this->rollBackSince('database/migrations/2026_12_31_000001_add_pay_code_timings.php');
        [$columns, $rows] = [$this->columns(), $this->rows()];
        $this->assertCount(2, $rows['pay_codes']);   // the seed's one and this one

        $this->migrateAgainBeforeEmployerMonths();

        foreach ($this->columns() as $table => $names) {
            $this->assertEqualsCanonicalizing($table === 'pay_codes' ? [...$columns[$table], ...self::PAY_CODE_TIMINGS] : $columns[$table], $names, $table);
        }
        $after = $this->rows();
        foreach ($after['pay_codes'] as $i => $row) {
            $this->assertSame([], array_filter(array_intersect_key($row, array_flip(self::PAY_CODE_TIMINGS)), fn ($v) => $v !== null));
            $after['pay_codes'][$i] = array_diff_key($row, array_flip(self::PAY_CODE_TIMINGS));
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
