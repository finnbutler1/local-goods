<?php

namespace Tests\Feature;

use App\Models\Employee;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * Tests share one copy of the demo data (Tests\Concerns\LoadsDemoDataOnce, ADR 0054). The copy
 * must hold what a real load holds, and nothing a test does may reach the next one.
 */
class SharedDemoDataTest extends TestCase
{
    use RefreshDatabase;
    use SeedsOnAFixedDate;

    /** Different every time or on purpose: row ids and links, random codes and their hashes. */
    private const NOT_COMPARED = '/(^id$|_id$|_ids$|_hash$|^password$|token|^pay_code|^code$|_key$|fingerprint|^details$|^signals$|^once_ref$)/';

    /** Rows the migrations write, on the real clock: their times are when each database was built. */
    private const FROM_MIGRATIONS = ['districts', 'district_signup_changes', 'payment_limit_changes'];

    public static function turns(): array
    {
        return ['first' => [1], 'second' => [2], 'third' => [3], 'fourth' => [4]];
    }

    #[DataProvider('turns')]
    public function test_every_test_gets_the_demo_as_it_was_loaded(int $turn): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->assertSame('Jordan Rivera (demo)', Employee::orderBy('id')->firstOrFail()->display_name);

        // What the next turn must not see.
        Employee::query()->update(['display_name' => "Changed in turn {$turn}"]);
        DB::transaction(fn () => DB::table('credit_ledger_entries')->limit(1)->delete());
        $this->assertSame(0, Employee::where('display_name', 'like', 'Jordan%')->count());
    }

    public function test_the_shared_copy_holds_what_a_real_load_holds(): void
    {
        $this->seedOnAFixedDate();
        // A changed setting that the seed never reads: this one loads for real.
        config(['localgoods.not_a_setting' => 'only to load for real']);
        $this->seed(DatabaseSeeder::class);
        $this->assertFalse($this->usesSharedDemoData());
        $real = $this->rows();

        $this->refreshApplicationForAnotherTest();
        for ($i = 0; $i < 3; $i++) {
            $this->seedOnAFixedDate();
            $this->seed(DatabaseSeeder::class);
            if ($this->usesSharedDemoData()) {
                break;
            }
            $this->refreshApplicationForAnotherTest();
        }
        $this->assertTrue($this->usesSharedDemoData());
        $this->assertGreaterThan(70000, Employee::min('id'), 'Ids of shared data must not start at 1.');
        $this->assertSame($real, $this->rows());
    }

    private function refreshApplicationForAnotherTest(): void
    {
        $this->tearDown();
        $this->setUp();
    }

    /** @return array<string, list<string>> every row of every table, in order, without what differs by design */
    private function rows(): array
    {
        $rows = [];
        foreach (array_diff(array_column(Schema::getTables(), 'name'), ['migrations', 'sqlite_sequence']) as $table) {
            $query = DB::table($table);
            if (Schema::hasColumn($table, 'id')) {
                $query->orderBy('id');
            }
            $rows[$table] = $query->get()->map(fn ($row) => json_encode(array_filter((array) $row,
                fn ($column) => ! preg_match(self::NOT_COMPARED, $column)
                    && ! (in_array($table, self::FROM_MIGRATIONS, true) && str_ends_with($column, '_at')), ARRAY_FILTER_USE_KEY)))->all();
        }
        ksort($rows);

        return $rows;
    }
}
