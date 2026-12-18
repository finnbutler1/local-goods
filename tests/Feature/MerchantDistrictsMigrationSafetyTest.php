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
 * The merchant application districts migration (ADR 0047 step 9) runs on
 * the live RDS database. It adds one column on districts and one on
 * district_signup_changes, makes merchants.bid_id nullable, and opens every
 * demo district to merchant applications with one log row each. Rolling it
 * back removes exactly those; running it again changes nothing. Rolling
 * back refuses, before any change, once a merchant has no BID or a person
 * has used the switch. Runs on SQLite and in CI's MySQL job.
 */
class MerchantDistrictsMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;

    private const MIGRATION = 'database/migrations/2026_12_17_000001_add_merchant_application_districts.php';

    private function seedDemo(): void
    {
        foreach (['platform_admin', 'bid_admin', 'employer_admin', 'employee', 'merchant'] as $role) {
            config(["demo.accounts.{$role}.password" => 'fake-demo-password-not-a-real-one']);
        }
        $this->seed(DatabaseSeeder::class);
        (new DemoAccountSeeder)->run();
        $this->withRetiredColumns();   // bid_id as it was before ADR 0047 step 11 part B
    }

    public function test_it_opens_the_demo_district_and_changes_nothing_else(): void
    {
        $this->seedDemo();
        $demo = DB::table('districts')->where('is_demo', true)->orderBy('id')->pluck('id')->all();
        $this->assertNotEmpty($demo);
        $this->assertSame($demo, DB::table('districts')->whereNotNull('merchant_applications_opened_at')->orderBy('id')->pluck('id')->all(),
            'Every demo district (on live, the Golden Triangle) is open to merchant applications');
        $log = DB::table('district_signup_changes')->where('kind', 'merchant')->orderBy('id')->get();
        $this->assertSame($demo, $log->pluck('district_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(['opened'], $log->pluck('action')->unique()->values()->all());
        $this->assertNull($log->first()->changed_by_user_id, 'No person is named as having opened it');
        $this->assertTrue($this->bidIdNullable());

        $tables = $this->tables();
        $columns = $this->columns($tables);
        $rows = $this->rows($tables);
        // Rolling back fills a missing bid_id from the district's BID (nothing writes it since ADR 0047 step 11).
        $merchants = DB::table('merchants')->orderBy('id')->get()->map(fn ($r) => (array) $r)
            ->map(fn ($r) => ['bid_id' => $r['bid_id'] ?? DB::table('bids')->where('district_id', $r['district_id'])->value('id')] + $r)->all();
        $employerChanges = DB::table('district_signup_changes')->where('kind', 'employer')->count();

        $this->rollBackSince(self::MIGRATION);
        $this->assertSame($tables, $this->tables(), 'No table is added or dropped');
        $without = $columns;
        $without['districts'] = array_values(array_diff($columns['districts'], ['merchant_applications_opened_at']));
        $without['district_signup_changes'] = array_values(array_diff($columns['district_signup_changes'], ['kind']));
        // The email migration (ADR 0047 step 10) is later and rolls back too: its two columns go.
        $without['users'] = array_values(array_diff($columns['users'], ['email_verification_required', 'is_reviewer']));
        $without['invitations'] = array_values(array_diff($columns['invitations'], ['email_proof_hash']));
        $this->assertEquals($without, $this->columns($tables), 'Only the two new columns go');
        $this->assertSame($employerChanges, DB::table('district_signup_changes')->count(), 'Only the backfill\'s log rows go');
        $this->assertSame(array_diff_key($rows, ['district_signup_changes' => 1]), array_diff_key($this->rows($tables), ['district_signup_changes' => 1]), 'No other row changes');
        $this->assertFalse($this->bidIdNullable(), 'merchants.bid_id is required again');
        $this->assertEquals($merchants, DB::table('merchants')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'Merchants unchanged but the filled BID');

        $this->migrateAgain();
        $this->assertEquals($columns, $this->columns($tables));
        $this->assertEquals($rows, $this->rows($tables));
        $this->assertTrue($this->bidIdNullable());

        (require base_path(self::MIGRATION))->up();
        $this->assertEquals($rows, $this->rows($tables), 'Running it again changes nothing');
    }

    public function test_step_8_log_rows_read_as_employer_changes(): void
    {
        $this->seedDemo();
        $this->rollBackSince(self::MIGRATION);
        $district = DB::table('districts')->orderBy('id')->value('id');
        DB::table('district_signup_changes')->insert(['district_id' => $district, 'action' => 'opened', 'reason' => 'A step-8 change.', 'created_at' => now()]);

        $this->migrateAgain();

        $this->assertSame('employer', DB::table('district_signup_changes')->where('reason', 'A step-8 change.')->value('kind'));
        DB::table('district_signup_changes')->where('reason', 'A step-8 change.')->delete();
    }

    public function test_rolling_back_refuses_once_a_merchant_has_no_bid_to_take(): void
    {
        $this->seedDemo();
        $merchant = DB::table('merchants')->orderBy('id')->first();
        // No BID and no district to take one from (ADR 0047 step 11 fills it from the district's BID otherwise).
        DB::table('merchants')->where('id', $merchant->id)->update(['bid_id' => null, 'district_id' => null]);
        $this->assertRefused('Nothing was changed');
        $this->assertNull(DB::table('merchants')->where('id', $merchant->id)->value('bid_id'), 'Refused before any write');
        DB::table('merchants')->where('id', $merchant->id)->update(['bid_id' => $merchant->bid_id, 'district_id' => $merchant->district_id]);   // so the test's own rollback can run
    }

    public function test_rolling_back_fills_a_missing_bid_from_the_district(): void
    {
        $this->seedDemo();
        DB::table('merchants')->update(['bid_id' => null]);   // nothing writes it since ADR 0047 step 11

        $this->rollBackSince(self::MIGRATION);

        $bid = DB::table('bids')->where('district_id', DB::table('districts')->orderBy('id')->value('id'))->value('id');
        $this->assertSame(0, DB::table('merchants')->whereNull('bid_id')->count());
        $this->assertSame([(int) $bid], DB::table('merchants')->distinct()->pluck('bid_id')->map(fn ($v) => (int) $v)->all());
        $this->migrateAgain();
    }

    public function test_rolling_back_refuses_once_a_person_used_the_switch(): void
    {
        $this->seedDemo();
        $district = DB::table('districts')->orderBy('id')->value('id');
        $id = DB::table('district_signup_changes')->insertGetId(['district_id' => $district, 'kind' => 'merchant', 'action' => 'closed', 'reason' => 'Closing for a week.', 'created_at' => now()]);
        $this->assertRefused('Nothing was changed');
        DB::table('district_signup_changes')->where('id', $id)->delete();
    }

    private function assertRefused(string $message): void
    {
        $tables = $this->tables();
        $columns = $this->columns($tables);
        try {
            (require base_path(self::MIGRATION))->down();
            $this->fail('Rolling back should refuse');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertEquals($columns, $this->columns($tables));
        $this->assertTrue($this->bidIdNullable());
    }

    private function bidIdNullable(): bool
    {
        $column = collect(Schema::getColumns('merchants'))->firstWhere('name', 'bid_id');

        return $column === null || (bool) $column['nullable'];   // gone since ADR 0047 step 11 part B: nothing requires it
    }

    /** @return list<string> */
    private function tables(): array
    {
        $names = array_map(fn ($t) => is_array($t) ? $t['name'] : $t, Schema::getTables());
        sort($names);

        // The email tables (ADR 0047 step 10) come from a later migration and roll back with this one, empty.
        return array_values(array_diff($names, ['migrations', 'contact_replies', 'email_opt_outs', 'email_sends']));
    }

    /** @return array<string, list<string>> */
    private function columns(array $tables): array
    {
        // users.role and the bid_ids come and go with part B (ADR 0047 step 11); its own test checks them.
        return $this->withoutRetiredColumns(collect($tables)->mapWithKeys(function ($t) {
            $columns = Schema::getColumnListing($t);
            sort($columns);

            return [$t => $columns];
        })->all());
    }

    /** @return array<string, int> */
    private function rows(array $tables): array
    {
        return collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }
}
