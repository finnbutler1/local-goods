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
 * The employer sign-up migration (ADR 0047 step 8) runs on the live RDS
 * database. It adds four empty tables and one empty column on districts,
 * and makes employers.bid_id nullable; no row changes. Rolling it back
 * removes exactly those and touches nothing else; running it again changes
 * nothing. Rolling back refuses, before any change, once an employer has
 * no BID. Runs on SQLite and in CI's MySQL job.
 */
class EmployerSignupMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;

    private const MIGRATION = 'database/migrations/2026_12_16_000001_add_employer_signup.php';

    private const NEW_TABLES = ['district_signup_changes', 'employer_application_events', 'employer_applications', 'employer_terms_acceptances'];

    private function seedDemo(): void
    {
        foreach (['platform_admin', 'bid_admin', 'employer_admin', 'employee', 'merchant'] as $role) {
            config(["demo.accounts.{$role}.password" => 'fake-demo-password-not-a-real-one']);
        }
        $this->seed(DatabaseSeeder::class);
        (new DemoAccountSeeder)->run();
        $this->withRetiredColumns();   // bid_id as it was before ADR 0047 step 11 part B
    }

    public function test_it_only_adds_empty_tables_and_columns(): void
    {
        $this->seedDemo();
        $tables = $this->tables();
        foreach (self::NEW_TABLES as $table) {
            $this->assertContains($table, $tables);
        }
        $columns = $this->columns($tables);
        $rows = $this->rows($tables);
        foreach (self::NEW_TABLES as $table) {
            // district_signup_changes: the later step-9 migration logs opening the demo district to merchant applications.
            $later = $table === 'district_signup_changes' ? DB::table($table)->where('kind', 'merchant')->count() : 0;
            $this->assertSame($later, $rows[$table], "{$table} starts empty");
        }
        $this->assertSame(0, DB::table('districts')->whereNotNull('employer_signup_opened_at')->count(), 'No district is open to sign-up');
        $this->assertTrue($this->bidIdNullable());
        // Rolling back fills a missing bid_id from the district's BID (nothing writes it since ADR 0047 step 11).
        $bids = DB::table('employers')->orderBy('id')->get()
            ->mapWithKeys(fn ($e) => [$e->id => $e->bid_id ?? DB::table('bids')->where('district_id', $e->district_id)->value('id')])->all();

        $this->rollBackSince(self::MIGRATION);
        $this->assertSame(array_values(array_diff($tables, self::NEW_TABLES)), $this->tables(), 'Rolling back drops the new tables only');
        $without = array_diff_key($columns, array_flip(self::NEW_TABLES));
        // The step-9 migration is later and rolls back with this one: its districts column goes too.
        $without['districts'] = array_values(array_diff($without['districts'], ['employer_signup_opened_at', 'merchant_applications_opened_at']));
        // The email migration (ADR 0047 step 10) is later and rolls back too: its two columns go.
        $without['users'] = array_values(array_diff($without['users'], ['email_verification_required', 'is_reviewer']));
        $without['invitations'] = array_values(array_diff($without['invitations'], ['email_proof_hash']));
        $this->assertEquals($without, $this->columns($this->tables()), 'No other column changes');
        $this->assertEquals(array_diff_key($rows, array_flip(self::NEW_TABLES)), $this->rows($this->tables()), 'Rolling back changes no row');
        $this->assertFalse($this->bidIdNullable(), 'bid_id is required again');
        $this->assertSame($bids, DB::table('employers')->orderBy('id')->pluck('bid_id', 'id')->all());

        $this->migrateAgain();
        $this->assertSame($tables, $this->tables());
        $this->assertEquals($columns, $this->columns($tables));
        $this->assertEquals($rows, $this->rows($tables));
        $this->assertTrue($this->bidIdNullable());

        (require base_path(self::MIGRATION))->up();
        $this->assertEquals($rows, $this->rows($tables), 'Running it again changes nothing');
    }

    public function test_rolling_back_refuses_before_any_change_once_an_employer_has_no_bid(): void
    {
        $this->seedDemo();
        DB::table('employers')->insert(['bid_id' => null, 'name' => 'No BID employer',   // no district, so no BID to take (ADR 0047 step 11)
            'monthly_allowance_cents' => 0, 'is_demo' => false, 'created_at' => now(), 'updated_at' => now()]);
        $tables = $this->tables();

        try {
            (require base_path(self::MIGRATION))->down();
            $this->fail('Rolling back should refuse');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Nothing was changed', $e->getMessage());
        }
        $this->assertSame($tables, $this->tables());
        $this->assertTrue($this->bidIdNullable());
        DB::table('employers')->where('name', 'No BID employer')->delete(); // so the test's own rollback can run
    }

    public function test_rolling_back_fills_a_missing_bid_from_the_district(): void
    {
        $this->seedDemo();
        DB::table('employers')->update(['bid_id' => null]);   // nothing writes it since ADR 0047 step 11

        $this->rollBackSince(self::MIGRATION);

        $this->assertSame(0, DB::table('employers')->whereNull('bid_id')->count());
        $this->assertFalse($this->bidIdNullable());
        $this->migrateAgain();
    }

    private function bidIdNullable(): bool
    {
        $column = collect(Schema::getColumns('employers'))->firstWhere('name', 'bid_id');

        return $column === null || (bool) $column['nullable'];   // gone since ADR 0047 step 11 part B: nothing requires it
    }

    /** @return list<string> */
    private function tables(): array
    {
        $names = array_map(fn ($t) => is_array($t) ? $t['name'] : $t, Schema::getTables());
        sort($names);

        // The email tables (ADR 0047 step 10) come from a later migration and roll back with this one, empty.
        return array_values(array_diff($names, ['migrations', 'contact_replies', 'email_opt_outs', 'email_sends', 'money_checks', 'payout_repayments', 'form_submissions', 'payment_limit_changes', 'alert_emails', 'alert_problems', 'app_errors', 'alert_state', 'admin_audit_events', ...self::MERCHANT_CHECK_TABLES, ...self::EMPLOYER_MONTH_TABLES, 'payroll_corrections', 'stripe_changes', 'stripe_movements', 'stripe_shortfall_settlements']));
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
