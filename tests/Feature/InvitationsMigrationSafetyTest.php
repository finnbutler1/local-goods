<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoAccountSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrations;
use Tests\TestCase;

/**
 * The invitations migration (ADR 0047 step 6) runs on the live RDS
 * database. It only creates one empty table; rolling it back removes that
 * table and touches no other table, column or row; running it again changes
 * nothing. Runs on SQLite and in CI's MySQL job.
 */
class InvitationsMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;

    private const MIGRATION = 'database/migrations/2026_12_15_000001_create_invitations.php';

    public function test_it_only_adds_one_empty_table(): void
    {
        foreach (['platform_admin', 'bid_admin', 'employer_admin', 'employee', 'merchant'] as $role) {
            config(["demo.accounts.{$role}.password" => 'fake-demo-password-not-a-real-one']);
        }
        $this->seed(DatabaseSeeder::class);
        (new DemoAccountSeeder)->run();
        $tables = $this->tables();
        $this->assertContains('invitations', $tables);
        $columns = $this->columns($tables);
        $rows = $this->rows($tables);
        $this->assertSame(0, $rows['invitations']);

        $this->rollBackSince(self::MIGRATION);
        $this->assertSame(array_values(array_diff($tables, ['invitations'])), $this->tables(), 'Rolling back drops invitations only');
        $without = array_diff_key($columns, ['invitations' => true]);
        $this->assertEquals($without, $this->columns($this->tables()), 'No other column changes');
        $this->assertEquals(array_diff_key($rows, ['invitations' => true]), $this->rows($this->tables()), 'Rolling back changes no row');

        $this->migrateAgain();
        $this->assertSame($tables, $this->tables());
        $this->assertEquals($columns, $this->columns($tables));
        $this->assertEquals($rows, $this->rows($tables));

        (require base_path(self::MIGRATION))->up();
        $this->assertEquals($rows, $this->rows($tables), 'Running it again changes nothing');
    }

    /** @return list<string> */
    private function tables(): array
    {
        $names = array_map(fn ($t) => is_array($t) ? $t['name'] : $t, Schema::getTables());
        sort($names);

        return array_values(array_diff($names, ['migrations']));
    }

    /** @return array<string, list<string>> */
    private function columns(array $tables): array
    {
        return collect($tables)->mapWithKeys(function ($t) {
            $columns = Schema::getColumnListing($t);
            sort($columns);

            return [$t => $columns];
        })->all();
    }

    /** @return array<string, int> */
    private function rows(array $tables): array
    {
        return collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }
}
