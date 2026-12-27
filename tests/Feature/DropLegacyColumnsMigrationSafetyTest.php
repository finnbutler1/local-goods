<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoAccountSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\RollsBackMigrations;
use Tests\TestCase;

/**
 * Retiring users.role, employers.bid_id and merchants.bid_id, part B (ADR
 * 0047 step 11): the migration runs on the live RDS database. It drops the
 * three columns (and both foreign keys) and nothing else. It refuses before
 * any change while a non-reviewer login has no membership at all, or while
 * App\Support\LegacyColumns exists. Rolling it back puts the columns back
 * and fills them from the current model. Runs on SQLite and in CI's MySQL job.
 */
class DropLegacyColumnsMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;

    private const MIGRATION = 'database/migrations/2026_12_20_000001_drop_legacy_role_and_bid_columns.php';

    private function seedDemo(): void
    {
        foreach (['platform_admin', 'bid_admin', 'employer_admin', 'employee', 'merchant'] as $role) {
            config(["demo.accounts.{$role}.password" => 'fake-demo-password-not-a-real-one']);
        }
        $this->seed(DatabaseSeeder::class);
        (new DemoAccountSeeder)->run();
    }

    public function test_it_drops_only_the_three_columns_and_rolling_back_fills_them(): void
    {
        $this->seedDemo();
        $this->assertFalse(Schema::hasColumn('users', 'role'));
        $this->assertFalse(Schema::hasColumn('employers', 'bid_id'));
        $this->assertFalse(Schema::hasColumn('merchants', 'bid_id'));
        $tables = $this->tables();
        $columns = $this->columns($tables);
        $rows = $this->rows($tables);

        // Logins in every shape down() has to name.
        $now = now();
        $district = DB::table('districts')->where('slug', config('districts.default_slug'))->value('id');
        $employer = DB::table('employers')->orderBy('id')->value('id');
        $several = $this->login('several@inbox.test');
        $this->member($several, 'district', $district, 'bid_admin');          // lowest id: the default
        $this->member($several, 'employer', $employer, 'employer_admin');
        $removedOnly = $this->login('removed@inbox.test');
        $this->member($removedOnly, 'employer', $employer, 'employee', $now->copy()->subDays(9));
        $this->member($removedOnly, 'employer', $employer, 'employer_admin', $now->copy()->subDays(2));   // most recently removed
        // A real district with no BID row, and an employer and merchant in it.
        $copy = (array) DB::table('districts')->where('id', $district)->first();
        unset($copy['id']);
        $noBid = DB::table('districts')->insertGetId(['name' => 'No BID District', 'slug' => 'no-bid', 'is_demo' => false] + $copy);
        $lonelyEmployer = DB::table('employers')->insertGetId(['district_id' => $noBid, 'name' => 'No BID Co', 'monthly_allowance_cents' => 0, 'is_demo' => false, 'created_at' => $now, 'updated_at' => $now]);
        $lonelyShop = DB::table('merchants')->insertGetId(['district_id' => $noBid, 'name' => 'No BID Shop', 'category' => 'cafe', 'address' => '1 Test St NW', 'is_demo' => false, 'created_at' => $now, 'updated_at' => $now]);

        $this->rollBackSince(self::MIGRATION);
        $this->assertTrue(Schema::hasColumn('users', 'role'));
        $this->assertTrue(Schema::hasColumn('employers', 'bid_id'));
        $this->assertTrue(Schema::hasColumn('merchants', 'bid_id'));

        $roleOf = fn (string $email) => DB::table('users')->where('email', $email)->value('role');
        $this->assertSame('judge', $roleOf(config('demo.accounts.judge.email')), 'Reviewers');
        foreach (['platform_admin', 'bid_admin', 'employer_admin', 'employee', 'merchant'] as $role) {
            $this->assertSame($role, $roleOf(config("demo.accounts.{$role}.email")), "The demo {$role} login");
        }
        $this->assertSame('bid_admin', $roleOf('several@inbox.test'), 'Several active: the lowest-id one');
        $this->assertSame('employer_admin', $roleOf('removed@inbox.test'), 'Only removed: the most recently removed');
        $this->assertSame(0, DB::table('users')->whereNull('role')->count());

        $bid = DB::table('bids')->where('district_id', $district)->value('id');
        $this->assertSame([(int) $bid], DB::table('employers')->where('id', '!=', $lonelyEmployer)->distinct()->pluck('bid_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([(int) $bid], DB::table('merchants')->where('id', '!=', $lonelyShop)->distinct()->pluck('bid_id')->map(fn ($v) => (int) $v)->all());
        $this->assertNull(DB::table('employers')->where('id', $lonelyEmployer)->value('bid_id'), 'No BID row: no BID');
        $this->assertNull(DB::table('merchants')->where('id', $lonelyShop)->value('bid_id'));

        // The rows added above go, then migrating again gives exactly what we started with.
        DB::table('organization_memberships')->whereIn('user_id', [$several, $removedOnly])->delete();
        DB::table('users')->whereIn('id', [$several, $removedOnly])->delete();
        DB::table('employers')->where('id', $lonelyEmployer)->delete();
        DB::table('merchants')->where('id', $lonelyShop)->delete();
        DB::table('districts')->where('id', $noBid)->delete();

        $this->migrateAgain();
        $this->assertEquals($columns, $this->columns($tables), 'Only the three columns are dropped, again');
        // The audit log is a later table: its one line (a platform admin was added) goes with it.
        $this->assertEquals(['admin_audit_events' => 0] + $rows, $this->rows($tables), 'No row is added or removed');

        (require base_path(self::MIGRATION))->up();
        $this->assertEquals($columns, $this->columns($tables), 'Running it again changes nothing');
    }

    public function test_it_refuses_before_any_change_while_a_login_has_no_membership(): void
    {
        $this->seedDemo();
        $this->rollBackSince(self::MIGRATION);
        $this->login('never-linked@inbox.test');
        $columns = $this->columns($this->tables());
        $users = DB::table('users')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->assertRefused('1 login has no membership at all');
        $this->assertEquals($columns, $this->columns($this->tables()), 'No column changed');
        $this->assertEquals($users, DB::table('users')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'No row changed');

        DB::table('users')->where('email', 'never-linked@inbox.test')->delete();
        $this->migrateAgain();
    }

    public function test_removed_only_logins_and_reviewers_do_not_block_it(): void
    {
        $this->seedDemo();
        $this->rollBackSince(self::MIGRATION);
        $this->member($this->login('removed@inbox.test'), 'employer', DB::table('employers')->value('id'), 'employee', now());

        $this->migrateAgain();
        $this->assertFalse(Schema::hasColumn('users', 'role'));
    }

    public function test_it_refuses_while_the_rollback_writes_are_still_in_the_code(): void
    {
        $this->seedDemo();
        $this->rollBackSince(self::MIGRATION);
        $columns = $this->columns($this->tables());

        // As if part A's class were still deployed: any class that exists stands in for it.
        $this->assertRefused('LegacyColumns still exists', fn ($migration) => $migration->legacyClass = self::class);
        $this->assertEquals($columns, $this->columns($this->tables()), 'No column changed');
    }

    private function assertRefused(string $message, ?callable $prepare = null): void
    {
        $migration = require base_path(self::MIGRATION);
        if ($prepare !== null) {
            $prepare($migration);
        }
        try {
            $migration->up();
            $this->fail('The migration should refuse');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertStringContainsString('Nothing was changed.', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('users', 'role'));
        $this->assertTrue(Schema::hasColumn('employers', 'bid_id'));
        $this->assertTrue(Schema::hasColumn('merchants', 'bid_id'));
    }

    private function login(string $email): int
    {
        return DB::table('users')->insertGetId(['name' => 'Test Login', 'email' => $email, 'password' => '!',
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function member(int $user, string $type, ?int $organization, string $role, $revokedAt = null): void
    {
        DB::table('organization_memberships')->insert(['user_id' => $user, 'organization_type' => $type, 'organization_id' => $organization,
            'role' => $role, 'revoked_at' => $revokedAt, 'created_at' => now(), 'updated_at' => now()]);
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
