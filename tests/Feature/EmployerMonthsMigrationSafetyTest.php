<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrations;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/** Easier months (ADR 0061) will run on the live database: empty columns, three empty tables, nothing else, and safe to run twice. On SQLite and MySQL. */
class EmployerMonthsMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;
    use SeedsOnAFixedDate;

    private const FILE = 'database/migrations/2027_01_02_000001_add_employer_months.php';

    private const NEW_TABLES = ['employee_groups', 'employee_leaving_changes', 'sign_in_email_changes'];

    private const NEW_COLUMNS = [
        'employees' => ['employee_group_id', 'left_at', 'invite_email'],
        'users' => ['personal_email', 'personal_email_confirmed_at', 'personal_email_asked_at', 'sign_in_email_untrusted_at'],
    ];

    public function test_it_only_adds_empty_columns_and_tables_and_can_run_again(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        User::factory()->create(['email' => 'someone@inbox.test']);   // the seed makes no logins
        $this->rollBackSince(self::FILE);
        [$columns, $rows] = [$this->columns(), $this->rows()];
        $this->assertNotEmpty($rows['employees']);
        $this->assertNotEmpty($rows['users']);

        $this->migrateAgainBeforeBuildings();
        (require base_path(self::FILE))->up();   // as after a run that stopped halfway

        $now = $this->columns();
        $this->assertEqualsCanonicalizing([...array_keys($columns), ...self::NEW_TABLES], array_keys($now));
        foreach ($columns as $table => $names) {
            $this->assertEqualsCanonicalizing([...$names, ...self::NEW_COLUMNS[$table] ?? []], $now[$table], $table);
        }

        $after = $this->rows();
        foreach (self::NEW_TABLES as $table) {
            $this->assertSame([], $after[$table], $table);
            unset($after[$table]);
        }
        foreach (self::NEW_COLUMNS as $table => $names) {
            foreach ($after[$table] as $i => $row) {
                $this->assertSame([], array_filter(array_intersect_key($row, array_flip($names)), fn ($v) => $v !== null), $table);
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
