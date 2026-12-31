<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrations;
use Tests\TestCase;

/**
 * The contact_messages migration runs on the live RDS database. It only adds
 * one new table: rolling it back and running it again on the seeded demo
 * changes no other table, and the table keeps no IP address or browser
 * details. Runs on SQLite and in CI's MySQL job.
 */
class ContactMessagesMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;

    private const MIGRATION = 'database/migrations/2026_12_08_000001_create_contact_messages_table.php';

    public function test_it_only_adds_the_contact_messages_table(): void
    {
        $this->seed(DatabaseSeeder::class);
        $tablesWith = $this->tables();
        $counts = $this->rowCounts($tablesWith);

        $this->rollBackSince(self::MIGRATION);
        // rollBackSince also rolls back the migrations after this one; their own safety tests check their tables.
        $later = ['credit_opt_out_changes', 'organization_memberships', 'invitations', 'district_signup_changes', 'employer_application_events', 'employer_applications', 'employer_terms_acceptances', 'email_sends', 'email_opt_outs', 'money_checks', 'payout_repayments', 'form_submissions', 'payment_limit_changes', 'alert_emails', 'alert_problems', 'app_errors', 'alert_state', 'admin_audit_events', ...self::MERCHANT_CHECK_TABLES, ...self::EMPLOYER_MONTH_TABLES, 'payroll_corrections', 'stripe_changes', 'stripe_movements', 'stripe_shortfall_settlements'];
        $this->assertSame(['contact_messages', 'contact_replies'], array_values(array_diff($tablesWith, $this->tables(), $later)));

        $this->migrateAgain();
        $this->assertSame($tablesWith, $this->tables());
        $this->assertSame($counts, $this->rowCounts($tablesWith));

        $columns = Schema::getColumnListing('contact_messages');
        foreach (['ip', 'ip_address', 'user_agent'] as $column) {
            $this->assertNotContains($column, $columns);
        }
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
