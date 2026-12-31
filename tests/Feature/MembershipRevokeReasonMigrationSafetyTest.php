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
 * The revoke_reason migration (ADR 0047 step 5) runs on the live RDS
 * database. It only adds one nullable string to organization_memberships;
 * rolling it back removes that column and touches no other table, column
 * or row; running it again changes nothing. Runs on SQLite and in CI's
 * MySQL job.
 */
class MembershipRevokeReasonMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;

    private const MIGRATION = 'database/migrations/2026_12_14_000001_add_revoke_reason_to_organization_memberships.php';

    public function test_it_only_adds_one_empty_column(): void
    {
        foreach (['platform_admin', 'bid_admin', 'employer_admin', 'employee', 'merchant'] as $role) {
            config(["demo.accounts.{$role}.password" => 'fake-demo-password-not-a-real-one']);
        }
        $this->seed(DatabaseSeeder::class);
        (new DemoAccountSeeder)->run();
        $tables = $this->tables();
        $columns = $this->columns($tables);
        $rows = $this->rows($tables);
        $this->assertGreaterThan(0, DB::table('organization_memberships')->count());

        $this->rollBackSince(self::MIGRATION);
        $this->assertSame($tables, $this->tables(), 'No table is added or removed');
        $expected = $columns;
        $expected['organization_memberships'] = array_values(array_diff($columns['organization_memberships'], ['revoke_reason']));
        // The employer sign-up (ADR 0047 step 8) and merchant districts (step 9) migrations are later and roll back too: their districts columns go.
        $expected['districts'] = array_values(array_diff($columns['districts'], ['employer_signup_opened_at', 'merchant_applications_opened_at']));
        $expected['users'] = array_values(array_diff($columns['users'], ['email_verification_required', 'is_reviewer']));   // email, step 10
        $this->assertEquals($expected, $this->columns($tables), 'Rolling back drops revoke_reason only');
        $this->assertEquals($rows, $this->rows($tables), 'Rolling back changes no row');

        $this->migrateAgain();
        $this->assertEquals($columns, $this->columns($tables));
        $this->assertSame(0, DB::table('organization_memberships')->whereNotNull('revoke_reason')->count(), 'Empty on every existing row');
        $this->assertEquals($rows, $this->rows($tables));

        (require base_path(self::MIGRATION))->up();
        $this->assertEquals($rows, $this->rows($tables), 'Running it again changes nothing');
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

    /** @return array<string, int|list<array<string, mixed>>> memberships in full (but revoke_reason), every other table by count */
    private function rows(array $tables): array
    {
        return collect($tables)->mapWithKeys(fn ($t) => [$t => $t === 'organization_memberships'
            ? DB::table($t)->orderBy('id')->get()->map(function ($r) {
                $r = (array) $r;
                unset($r['revoke_reason']);

                return $r;
            })->all()
            : DB::table($t)->count()])->all();
    }
}
