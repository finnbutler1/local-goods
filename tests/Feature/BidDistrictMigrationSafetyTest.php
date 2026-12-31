<?php

namespace Tests\Feature;

use App\Models\Bid;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrations;
use Tests\TestCase;
use Throwable;

/**
 * The bids.district_id migration (ADR 0047 step 2) runs on the live RDS
 * database. It only adds one column to bids and links the one BID to the
 * default district; it stops before changing anything when there is more
 * than one BID. Rolling it back and running it again changes no other
 * table, column or row, and running the backfill twice changes nothing.
 * Runs on SQLite and in CI's MySQL job.
 */
class BidDistrictMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;

    private const MIGRATION = 'database/migrations/2026_12_12_000001_add_district_to_bids.php';

    public function test_it_only_adds_the_column_and_links_the_bid_to_the_default_district(): void
    {
        $this->seed(DatabaseSeeder::class);
        // As on live then: every employer and merchant carried the BID (part B's rollback fills it, ADR 0047 step 11).
        $this->withRetiredColumns();
        $tables = $this->tables();
        $bidColumns = Schema::getColumnListing('bids');
        $rows = $this->rows($tables);
        $district = DB::table('districts')->where('slug', config('districts.default_slug'))->value('id');
        $this->assertNotNull($district);

        DB::table('bids')->update(['district_id' => null]);   // as on live: the column arrives empty, the backfill fills it
        $this->rollBackSince(self::MIGRATION);
        $this->assertSame($tables, $this->tables(), 'No table is added or removed');
        // is_demo (ADR 0047 step 3) is a later migration, rolled back with this one.
        $this->assertSame(['district_id', 'is_demo'], array_values(array_diff($bidColumns, Schema::getColumnListing('bids'))));
        $this->assertEquals($this->without($rows, 'bids'), $this->without($this->rows($tables), 'bids'), 'Rolling back changes no other row');

        $this->migrateAgain();
        $this->assertSame($tables, $this->tables());
        $this->assertEqualsCanonicalizing($bidColumns, Schema::getColumnListing('bids'));
        $this->assertEquals($rows, $this->rows($tables), 'Migrating changes no row but linking the BID');
        $this->assertSame([(int) $district], DB::table('bids')->pluck('district_id')->map(fn ($id) => (int) $id)->all());

        $migration = require base_path(self::MIGRATION);
        $this->assertSame(0, $migration->backfill(), 'Running the backfill again changes nothing');
        $this->assertEquals($rows, $this->rows($tables));
    }

    public function test_it_stops_before_changing_anything_when_there_is_more_than_one_bid(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->rollBackSince(self::MIGRATION);
        // Query builder: the schema is from before later migrations (is_demo), which the model now writes.
        DB::table('bids')->insert(['name' => 'Second BID (synthetic)', 'city' => 'Washington, DC', 'created_at' => now(), 'updated_at' => now()]);

        try {
            Artisan::call('migrate', ['--force' => true]);
            $this->fail('The migration should refuse to guess which BID runs the district.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('found 2 BIDs, expected at most 1. Nothing was changed.', $e->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('bids', 'district_id'), 'No column is left behind');
    }

    public function test_an_empty_database_migrates_and_the_seed_links_the_bid(): void
    {
        $this->assertSame(0, DB::table('bids')->count());
        $this->assertTrue(Schema::hasColumn('bids', 'district_id'));

        $this->seed(DatabaseSeeder::class);
        $bid = Bid::with('district')->sole();
        $this->assertSame(config('districts.default_slug'), $bid->district->slug);
        $this->assertTrue($bid->district->bid->is($bid));
    }

    /** @return list<string> */
    private function tables(): array
    {
        $names = array_map(fn ($t) => is_array($t) ? $t['name'] : $t, Schema::getTables());
        sort($names);

        // invitations (ADR 0047 step 6), the employer sign-up tables (step 8) and the email tables (step 10)
        // come from later migrations and roll back with this one, empty.
        return array_values(array_diff($names, ['migrations', 'invitations', 'district_signup_changes', 'employer_application_events', 'employer_applications', 'employer_terms_acceptances', 'contact_replies', 'email_opt_outs', 'email_sends', 'money_checks', 'payout_repayments', 'form_submissions', 'payment_limit_changes', 'alert_emails', 'alert_problems', 'app_errors', 'alert_state', 'admin_audit_events', ...self::MERCHANT_CHECK_TABLES, ...self::EMPLOYER_MONTH_TABLES, 'payroll_corrections', 'stripe_changes', 'stripe_movements', 'stripe_shortfall_settlements']));
    }

    /** @return array<string, int|list<array<string, mixed>>> bids in full, every other table by count */
    private function rows(array $tables): array
    {
        return collect($tables)->mapWithKeys(fn ($t) => [$t => $t === 'bids'
            ? DB::table('bids')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()
            : DB::table($t)->count()])->all();
    }

    private function without(array $rows, string $table): array
    {
        unset($rows[$table]);

        return $rows;
    }
}
