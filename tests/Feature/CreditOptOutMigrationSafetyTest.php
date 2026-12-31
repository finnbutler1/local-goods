<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrations;
use Tests\TestCase;

/**
 * The credit opt-out migration (ADR 0046) runs on the live RDS database. It
 * only adds one nullable column to employees (empty for every existing row,
 * so everyone keeps receiving credits) and one new table: rolling it back and
 * running it again on the seeded demo changes no other table or row. Runs on
 * SQLite and in CI's MySQL job.
 */
class CreditOptOutMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;

    private const MIGRATION = 'database/migrations/2026_12_09_000001_add_credit_opt_out_to_employees.php';

    public function test_it_only_adds_the_opt_out_column_and_the_log_table(): void
    {
        $this->seed(DatabaseSeeder::class);
        $tablesWith = $this->tables();
        $counts = $this->rowCounts($tablesWith);
        $employeeColumns = Schema::getColumnListing('employees');
        $employees = DB::table('employees')->orderBy('id')->get()->map(fn ($e) => (array) $e)->all();

        $this->assertSame(0, DB::table('employees')->whereNotNull('credits_opted_out_at')->count(), 'Everyone still receives credits');

        $this->rollBackSince(self::MIGRATION);
        // rollBackSince also rolls back the migrations after this one; their own safety tests check their tables.
        $later = ['organization_memberships', 'invitations', 'district_signup_changes', 'employer_application_events', 'employer_applications', 'employer_terms_acceptances', 'contact_replies', 'email_opt_outs', 'email_sends', 'money_checks', 'payout_repayments', 'form_submissions', 'payment_limit_changes', 'alert_emails', 'alert_problems', 'app_errors', 'alert_state', 'admin_audit_events', ...self::MERCHANT_CHECK_TABLES, ...self::EMPLOYER_MONTH_TABLES, 'payroll_corrections', 'stripe_changes', 'stripe_movements', 'stripe_shortfall_settlements'];
        $this->assertSame(['credit_opt_out_changes'], array_values(array_diff($tablesWith, $this->tables(), $later)));
        $this->assertSame(['credits_opted_out_at'], array_values(array_diff($employeeColumns, Schema::getColumnListing('employees'), self::EMPLOYER_MONTH_COLUMNS['employees'], self::PAYROLL_TAX_COLUMNS['employees'])));

        $this->migrateAgain();
        $this->assertSame($tablesWith, $this->tables());
        $this->assertSame($counts, $this->rowCounts($tablesWith));
        $this->assertEqualsCanonicalizing($employeeColumns, Schema::getColumnListing('employees'));
        $this->assertEquals($employees, DB::table('employees')->orderBy('id')->get()->map(fn ($e) => (array) $e)->all());
        $this->assertNotContains('reason', Schema::getColumnListing('credit_opt_out_changes'));
    }

    /** @return list<string> */
    private function tables(): array
    {
        $names = array_map(fn ($t) => is_array($t) ? $t['name'] : $t, Schema::getTables());
        sort($names);

        return $names;
    }

    /** @return array<string, int> */
    private function rowCounts(array $tables): array
    {
        return collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }
}
