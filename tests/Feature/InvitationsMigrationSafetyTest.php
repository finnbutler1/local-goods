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

    private const LATER_TABLES = ['district_signup_changes', 'employer_application_events', 'employer_applications', 'employer_terms_acceptances', 'contact_replies', 'email_opt_outs', 'email_sends', 'money_checks', 'payout_repayments', 'form_submissions', 'payment_limit_changes', 'alert_emails', 'alert_problems', 'app_errors', 'alert_state', 'admin_audit_events', ...self::MERCHANT_CHECK_TABLES, ...self::EMPLOYER_MONTH_TABLES, 'payroll_corrections', 'stripe_changes', 'stripe_movements', 'stripe_shortfall_settlements'];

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
        $rows = ['admin_audit_events' => 0] + $this->rows($tables);   // a later table: its one line (a platform admin was added) goes with it
        ksort($rows);
        $this->assertSame(0, $rows['invitations']);

        // The employer sign-up migration (ADR 0047 step 8) is later and rolls back with this one:
        // its empty tables and its empty districts column go too, and so does step 9's districts column.
        $gone = ['invitations', ...self::LATER_TABLES];
        $this->rollBackSince(self::MIGRATION);
        $this->assertSame(array_values(array_diff($tables, $gone)), $this->tables(), 'Rolling back drops invitations (and the later tables) only');
        $without = array_diff_key($columns, array_flip($gone));
        $without['districts'] = array_values(array_diff($without['districts'], ['employer_signup_opened_at', 'merchant_applications_opened_at']));
        $without['users'] = array_values(array_diff($without['users'], ['email_verification_required', 'is_reviewer']));   // email, step 10
        $this->assertEquals($without, $this->columns($this->tables()), 'No other column changes');
        $this->assertEquals(array_diff_key($rows, array_flip($gone)), $this->rows($this->tables()), 'Rolling back changes no row');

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
