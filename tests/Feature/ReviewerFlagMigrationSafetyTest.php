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
 * Retiring users.role, part A (ADR 0047 step 11): the migration runs on the
 * live RDS database. It adds users.is_reviewer and sets it true for exactly
 * the logins stored as judges; no other column or row changes. Rolling it
 * back removes the column and nothing else; running it again changes
 * nothing. Runs on SQLite and in CI's MySQL job.
 */
class ReviewerFlagMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;

    private const MIGRATION = 'database/migrations/2026_12_19_000001_add_is_reviewer_to_users.php';

    public function test_it_marks_exactly_the_judges_and_changes_nothing_else(): void
    {
        foreach (['platform_admin', 'bid_admin', 'employer_admin', 'employee', 'merchant'] as $role) {
            config(["demo.accounts.{$role}.password" => 'fake-demo-password-not-a-real-one']);
        }
        $this->seed(DatabaseSeeder::class);
        (new DemoAccountSeeder)->run();

        // The live database before this migration: judges known only by users.role.
        $this->rollBackSince(self::MIGRATION);
        $this->assertFalse(Schema::hasColumn('users', 'is_reviewer'));
        foreach (['judge', 'judge', 'bid_admin', 'employee'] as $i => $role) {
            $id = DB::table('users')->insertGetId(['name' => "Old login {$i}", 'email' => "old-{$i}@inbox.test", 'password' => '!',
                'role' => $role, 'created_at' => now(), 'updated_at' => now()]);
            if ($role !== 'judge') {   // every other login has a membership (part B's migration checks it)
                DB::table('organization_memberships')->insert(['user_id' => $id, 'organization_type' => $role === 'bid_admin' ? 'district' : 'employer',
                    'organization_id' => DB::table($role === 'bid_admin' ? 'districts' : 'employers')->orderBy('id')->value('id'),
                    'role' => $role, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $before = $this->users();
        $tables = $this->tables();
        $columns = $this->columns($tables);
        $judges = DB::table('users')->where('role', 'judge')->orderBy('id')->pluck('id')->all();
        $this->assertCount(3, $judges, 'The public judge and two more');

        // Only this migration: part B (the next one) drops users.role, which these checks compare.
        $this->artisan('migrate', ['--path' => self::MIGRATION])->assertSuccessful();
        $this->assertSame($judges, DB::table('users')->where('is_reviewer', true)->orderBy('id')->pluck('id')->all(), 'Exactly the judges');
        $this->assertSame(DB::table('users')->count() - 3, DB::table('users')->where('is_reviewer', false)->count());
        $this->assertEquals($before, $this->users(), 'No other value of any login changes');
        $after = $columns;
        $after['users'] = collect([...$after['users'], 'is_reviewer'])->sort()->values()->all();
        $this->assertEquals($after, $this->columns($tables), 'Only users.is_reviewer is new');

        (require base_path(self::MIGRATION))->up();
        $this->assertSame($judges, DB::table('users')->where('is_reviewer', true)->orderBy('id')->pluck('id')->all(), 'Running it again changes nothing');

        $this->rollBackSince(self::MIGRATION);
        $this->assertEquals($columns, $this->columns($tables), 'Rolling back removes only the new column');
        $this->assertEquals($before, $this->users());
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

    /** @return list<array<string, string>> every login, without the new column */
    private function users(): array
    {
        return DB::table('users')->orderBy('id')->get()
            ->map(fn ($row) => array_map(fn ($v) => (string) $v, array_diff_key((array) $row, ['is_reviewer' => 1])))
            ->all();
    }
}
