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
 * The email migration (ADR 0047 step 10) runs on the live RDS database. It
 * adds three empty tables and two columns and changes no row: every existing
 * login keeps email_verification_required false and its email_verified_at
 * as it was. Rolling it back removes exactly those; running it again
 * changes nothing. Runs on SQLite and in CI's MySQL job.
 */
class EmailDeliveryMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;

    private const MIGRATION = 'database/migrations/2026_12_18_000001_add_email_delivery.php';

    private const NEW_TABLES = ['contact_replies', 'email_opt_outs', 'email_sends'];

    public function test_it_only_adds_empty_tables_and_two_columns(): void
    {
        foreach (['platform_admin', 'bid_admin', 'employer_admin', 'employee', 'merchant'] as $role) {
            config(["demo.accounts.{$role}.password" => 'fake-demo-password-not-a-real-one']);
        }
        $this->seed(DatabaseSeeder::class);
        (new DemoAccountSeeder)->run();

        $tables = $this->tables();
        foreach (self::NEW_TABLES as $table) {
            $this->assertContains($table, $tables);
            $this->assertSame(0, DB::table($table)->count(), "{$table} starts empty");
        }
        $this->assertGreaterThan(0, DB::table('users')->count());
        $this->assertSame(0, DB::table('users')->where('email_verification_required', true)->count(), 'No existing login must verify');
        $columns = $this->columns($tables);
        $rows = $this->rows($tables);
        $users = $this->users();

        $this->rollBackSince(self::MIGRATION);
        $this->assertSame(array_values(array_diff($tables, self::NEW_TABLES)), $this->tables(), 'Rolling back drops the new tables only');
        $without = array_diff_key($columns, array_flip(self::NEW_TABLES));
        $without['users'] = array_values(array_diff($without['users'], ['email_verification_required', 'is_reviewer', ...self::EMPLOYER_MONTH_COLUMNS['users']]));
        $without['invitations'] = array_values(array_diff($without['invitations'], ['email_proof_hash']));
        $this->assertEquals($without, $this->columns($this->tables()), 'Only the two new columns go');
        $this->assertEquals(array_diff_key($rows, array_flip(self::NEW_TABLES)), $this->rows($this->tables()), 'Rolling back changes no row count');
        $this->assertEquals($users, $this->users(), 'No login changes');

        $this->migrateAgain();
        $this->assertEquals($columns, $this->columns($tables));
        $this->assertEquals($rows, $this->rows($tables));
        $this->assertEquals($users, $this->users(), 'email_verified_at untouched');

        (require base_path(self::MIGRATION))->up();
        $this->assertEquals($columns, $this->columns($tables), 'Running it again changes nothing');
    }

    public function test_the_send_log_and_opt_outs_never_hold_an_address_or_a_body(): void
    {
        foreach (['email_sends', 'email_opt_outs'] as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertNotContains($column, ['email', 'address', 'to', 'body', 'subject', 'html', 'text'], "{$table}.{$column}");
            }
        }
    }

    /** @return list<string> */
    private function tables(): array
    {
        $names = array_map(fn ($t) => is_array($t) ? $t['name'] : $t, Schema::getTables());
        sort($names);

        // The ADR 0051 tables come from a later migration and roll back with this one, empty.
        return array_values(array_diff($names, ['migrations', 'money_checks', 'payout_repayments', 'form_submissions', 'payment_limit_changes', 'alert_emails', 'alert_problems', 'app_errors', 'alert_state', 'admin_audit_events', ...self::MERCHANT_CHECK_TABLES, ...self::EMPLOYER_MONTH_TABLES, 'payroll_corrections', 'stripe_changes', 'stripe_movements', 'stripe_shortfall_settlements']));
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

    /** @return list<array<string, string>> */
    private function users(): array
    {
        return DB::table('users')->orderBy('id')->get()
            ->map(fn ($row) => array_map(fn ($v) => (string) $v, array_diff_key((array) $row, ['email_verification_required' => 1, 'is_reviewer' => 1, 'role' => 1] + self::LATER_COLUMNS)))
            ->all();
    }
}
