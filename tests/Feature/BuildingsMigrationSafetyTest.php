<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrations;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/** Residential buildings (ADR 0062) will run on the live database: four columns, every organization there an employer, nothing else, and safe to run twice. On SQLite and MySQL. */
class BuildingsMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;
    use SeedsOnAFixedDate;

    private const FILE = 'database/migrations/2027_01_03_000001_add_buildings.php';

    public function test_it_only_adds_four_columns_and_every_organization_stays_an_employer(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->rollBackSince(self::FILE);
        [$columns, $rows] = [$this->columns(), $this->rows()];
        $this->assertNotEmpty($rows['employers']);

        $this->migrateAgainBeforePayrollTax();
        (require base_path(self::FILE))->up();   // as after a run that stopped halfway

        foreach ($this->columns() as $table => $names) {
            $this->assertEqualsCanonicalizing([...$columns[$table] ?? [], ...$table === 'employers' ? self::BUILDING_COLUMNS : []], $names, $table);
        }
        $after = $this->rows();
        foreach ($after['employers'] as $i => $row) {
            $this->assertSame(['kind' => 'employer', 'move_in_cents' => null, 'renewal_cents' => null, 'referral_cents' => null], array_intersect_key($row, array_flip(self::BUILDING_COLUMNS)));
            $after['employers'][$i] = array_diff_key($row, array_flip(self::BUILDING_COLUMNS));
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
