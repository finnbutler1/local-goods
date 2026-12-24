<?php

namespace Tests\Feature;

use App\Console\Commands\RetentionPreview;
use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Models\MoneyCheck;
use App\Models\OrganizationMembership;
use App\Models\SolvencyCheckRun;
use App\Models\StripeChange;
use App\Models\StripeMovement;
use App\Models\StripeShortfallSettlement;
use App\Models\User;
use App\Services\DemoResetter;
use App\Services\Memberships\MembershipRetention;
use App\Services\ReviewerLinks;
use App\Services\Sandbox\Sandbox;
use App\Services\Sandbox\SandboxFiles;
use App\Support\RetiredDemoAccounts;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/**
 * Every way this app deletes or anonymizes anything, run with rows in the
 * ADR 0051 tables: none breaks, none leaves a row pointing at nothing, and
 * no ledger line or money record is ever lost (Reset demo, off on live, is
 * the one that clears the demo's ledger, whole).
 */
class StripeChangesDeletionTest extends TestCase
{
    use MakesStripeChanges;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use UsesSandboxes;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->admin = $this->fillStripeChangeTables();
        foreach (self::STRIPE_CHANGE_TABLES as $table) {
            $this->assertGreaterThan(0, DB::table($table)->count(), $table);
        }
    }

    public function test_a_money_record_something_points_at_cannot_be_deleted(): void
    {
        $change = StripeChange::sole();
        $before = $this->moneyRows();

        // Query builder: past the models, so it is the database that refuses.
        foreach ([['stripe_movements', StripeMovement::sole()->id], ['stripe_shortfall_settlements', StripeShortfallSettlement::sole()->id],
            ['stripe_changes', $change->id], ['credit_purchases', $change->credit_purchase_id]] as [$table, $id]) {
            $this->assertDeleteRefused($table, $id);
        }

        $this->assertEquals($before, $this->moneyRows());
    }

    public function test_a_payout_sweep_or_fee_payment_with_a_change_cannot_be_deleted(): void
    {
        $now = now();
        $payout = DB::table('merchant_payouts')->insertGetId(['merchant_id' => DB::table('merchants')->min('id'), 'amount_cents' => 500, 'status' => 'sent', 'created_at' => $now, 'updated_at' => $now]);
        $sweep = DB::table('operating_sweeps')->insertGetId(['amount_cents' => 500, 'channel' => 'stripe', 'status' => 'sent', 'reason' => 'Example', 'reviewed_against_cents' => 500, 'created_at' => $now, 'updated_at' => $now]);
        $fee = DB::table('bid_program_fee_payments')->insertGetId(['district_id' => DB::table('districts')->min('id'), 'program_year' => 1, 'period_starts_on' => '2026-01-01', 'period_ends_on' => '2026-12-31',
            'tier' => 'Example', 'member_businesses' => 1, 'amount_cents' => 500, 'currency' => 'usd', 'payment_token' => '00000000-0000-4000-8000-000000000001', 'created_at' => $now, 'updated_at' => $now]);

        foreach ([['merchant_payouts', 'merchant_payout_id', $payout], ['operating_sweeps', 'operating_sweep_id', $sweep], ['bid_program_fee_payments', 'bid_program_fee_payment_id', $fee]] as [$table, $column, $id]) {
            $this->stripeChange(['credit_purchase_id' => null, $column => $id]);
            $this->assertDeleteRefused($table, $id);
        }
        $this->assertNoOrphans();
    }

    public function test_deleting_the_admins_login_keeps_every_row_and_only_empties_who(): void
    {
        $before = $this->moneyRows();
        $this->assertSame($this->admin->id, StripeMovement::sole()->recorded_by_user_id);

        $this->admin->delete();

        $this->assertNull(StripeMovement::sole()->recorded_by_user_id);
        $this->assertNull(StripeShortfallSettlement::sole()->decided_by_user_id);
        $this->assertSame('Example reason (synthetic).', StripeShortfallSettlement::sole()->reason);
        $before['stripe_movements'][0]['recorded_by_user_id'] = null;
        $before['stripe_shortfall_settlements'][0]['decided_by_user_id'] = null;
        $this->assertEquals($before, $this->moneyRows());
        $this->assertNoOrphans();
    }

    public function test_deleting_a_solvency_result_keeps_the_daily_check(): void
    {
        $check = MoneyCheck::sole();
        $this->assertNotNull($check->solvency_check_id);

        SolvencyCheckRun::findOrFail($check->solvency_check_id)->delete();

        $this->assertSame([null, MoneyCheck::STATUS_PASSED], [$check->fresh()->solvency_check_id, $check->fresh()->status]);
        $this->assertNoOrphans();
    }

    public function test_every_daily_purge_keeps_every_money_row_even_ten_years_on(): void
    {
        $before = $this->moneyRows();
        $this->travelTo(now()->addYears(10));

        foreach (RetentionPreview::DAILY_PURGES as $purge) {
            $this->artisan($purge)->assertSuccessful();
        }

        $this->assertEquals($before, $this->moneyRows());
        $this->assertNoOrphans();
    }

    public function test_an_admin_who_recorded_or_settled_keeps_the_seven_year_membership_record(): void
    {
        $settledOnly = User::factory()->role(Role::PlatformAdmin)->create();
        $this->shortfallSettlement(StripeChange::sole(), $settledOnly);
        $plain = User::factory()->role(Role::PlatformAdmin)->create();
        $retention = app(MembershipRetention::class);

        $this->assertTrue($retention->touchedMoney($this->admin->memberships()->sole()));
        $this->assertTrue($retention->touchedMoney($settledOnly->memberships()->sole()));
        $this->assertFalse($retention->touchedMoney($plain->memberships()->sole()));

        $before = $this->moneyRows();
        OrganizationMembership::whereIn('user_id', [$this->admin->id, $settledOnly->id, $plain->id])->get()
            ->each(fn ($m) => $m->forceFill(['revoked_at' => now(), 'revoke_reason' => 'Left (fake test reason).'])->save());

        $this->travelTo(now()->addYears(2));
        $this->artisan('memberships:purge')->assertSuccessful();
        $this->assertSame([1, 1, 0], array_map(fn ($u) => $u->memberships()->count(), [$this->admin, $settledOnly, $plain]));

        $this->travelTo(now()->addYears(6));
        $this->artisan('memberships:purge')->assertSuccessful();
        $this->assertSame(0, $this->admin->memberships()->count());
        $this->assertEquals($before, $this->moneyRows(), 'The money rows, and who, stay');
    }

    public function test_anonymizing_reviewers_and_removing_the_retired_demo_judge_change_no_money_row(): void
    {
        config(['reviewers.judging_ends_at' => '2026-11-30 23:59']);
        $this->travelTo(Carbon::parse('2026-11-15 12:00', 'America/New_York'));
        [$judge] = app(ReviewerLinks::class)->invite('Pat Example', 'pat.judge@example.com', ReviewerType::ContestJudge);
        $retired = User::factory()->role(Role::Judge)->create(['name' => 'Casey Brooks', 'email' => RetiredDemoAccounts::EMAILS[0]]);
        $before = $this->moneyRows();

        $this->assertSame(1, RetiredDemoAccounts::cleanUp()['deleted']);
        $this->travelTo(Carbon::parse('2027-02-01 12:00', 'America/New_York'));
        $this->artisan('reviewers:retire', ['--anonymize' => true, '--apply' => true])->assertSuccessful();

        $this->assertNull($retired->fresh());
        $this->assertSame('Reviewer #'.$judge->id, $judge->fresh()->name);
        $this->assertEquals($before, $this->moneyRows());
        $this->assertNoOrphans();
    }

    public function test_sandbox_cleanup_removes_only_sandbox_files(): void
    {
        $this->setUpSandboxes();
        $files = app(SandboxFiles::class);
        $this->startSandbox();
        $id = $this->sandboxId();
        $before = $this->moneyRows();

        // Rows in the sandbox's own copy of the new tables too.
        $path = $files->databasePath($id);
        $this->assertSame(0, $this->countIn($path, 'stripe_changes'), 'The template has the new tables, empty');
        $pdo = new \PDO('sqlite:'.$path);
        $pdo->exec("INSERT INTO stripe_changes (kind, stripe_id, amount_cents, currency, status, state, read_at_ms) VALUES ('refund', 're_fake_sandbox', 100, 'usd', 'succeeded', 'waiting', 1)");
        $pdo = null;
        DB::purge(Sandbox::CONNECTION);

        // Start over deletes the old file; then the hourly prune deletes the expired new one.
        $this->startSandbox();
        $this->assertFileDoesNotExist($path);
        $second = $files->databasePath($this->sandboxId());
        $this->assertSame(0, $this->countIn($second, 'stripe_changes'));
        $this->travelTo(now()->addHours((int) config('sandbox.lifetime_hours') + 1));
        $this->artisan('sandbox:prune')->assertSuccessful();
        $this->assertFileDoesNotExist($second);

        $this->assertEquals($before, $this->moneyRows(), 'The real database is untouched');
    }

    public function test_the_deploys_seed_step_changes_nothing(): void
    {
        $before = $this->moneyRows();
        $this->artisan('demo:seed-if-empty')->expectsOutput('Demo data already present: nothing changed.')->assertSuccessful();
        $this->assertEquals($before, $this->moneyRows());
    }

    public function test_reset_demo_clears_the_demo_ledger_and_these_together(): void
    {
        app(DemoResetter::class)->reset();

        foreach (self::STRIPE_CHANGE_TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $this->assertGreaterThan(0, DB::table('credit_ledger_entries')->count(), 'Seeded again');
        $this->assertNoOrphans();
    }

    public function test_reset_demo_on_a_production_site_or_beside_a_real_organization_deletes_nothing(): void
    {
        $before = $this->moneyRows();
        DB::table('employers')->insert(['district_id' => DB::table('districts')->min('id'), 'name' => 'Real Employer (test)', 'monthly_allowance_cents' => 0, 'is_demo' => false, 'created_at' => now(), 'updated_at' => now()]);

        try {
            app(DemoResetter::class)->reset();
            $this->fail('Reset demo ran beside a real organization.');
        } catch (\RuntimeException $e) {
            $this->assertSame(DemoResetter::REAL_ORGANIZATIONS_EXIST, $e->getMessage());
        }
        $this->actingAs($this->admin);
        $this->app['env'] = 'production';
        $this->assertFalse($this->admin->can('reset-demo'));
        $this->app['env'] = 'testing';

        $this->assertEquals($before, $this->moneyRows());
    }

    private function countIn(string $path, string $table): int
    {
        return (int) (new \PDO('sqlite:'.$path))->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }

    private function assertDeleteRefused(string $table, int $id): void
    {
        try {
            // A savepoint, so the refusal doesn't end the test's own transaction.
            DB::transaction(fn () => DB::table($table)->where('id', $id)->delete());
        } catch (QueryException) {
            $this->assertTrue(DB::table($table)->where('id', $id)->exists());

            return;
        }
        $this->fail("The database let {$table} #{$id} be deleted.");
    }

    /** No row in these tables, or ledger line, points at a row that isn't there. */
    private function assertNoOrphans(): void
    {
        foreach ([...self::STRIPE_CHANGE_TABLES, 'credit_ledger_entries'] as $table) {
            foreach (Schema::getForeignKeys($table) as $key) {
                $column = $key['columns'][0];
                $this->assertSame(0, DB::table($table)->whereNotNull($column)->whereNotIn($column, DB::table($key['foreign_table'])->select('id'))->count(), "{$table}.{$column} points at a missing row");
            }
        }
    }
}
