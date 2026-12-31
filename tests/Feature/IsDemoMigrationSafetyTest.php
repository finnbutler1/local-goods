<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrations;
use Tests\TestCase;

/**
 * The is_demo migration (ADR 0047 step 3) runs on the live RDS database. It
 * only adds one boolean column to districts, bids, employers and merchants
 * and marks every row that exists then as demo (everything on live is
 * fictional). Rolling it back removes those four columns and touches no
 * other table, column or row; running it again changes nothing; a row added
 * afterwards starts as real. Runs on SQLite and in CI's MySQL job.
 */
class IsDemoMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;

    private const MIGRATION = 'database/migrations/2026_12_13_000001_add_is_demo_to_organizations.php';

    private const TABLES = ['districts', 'bids', 'employers', 'merchants'];

    public function test_it_only_adds_the_columns_and_marks_every_existing_row_demo(): void
    {
        $this->seed(DatabaseSeeder::class);
        $tables = $this->tables();
        $columns = $this->columns($tables);

        $this->rollBackSince(self::MIGRATION);
        $this->assertSame($tables, $this->tables(), 'No table is added or removed');
        foreach ($tables as $table) {
            // Later migrations roll back with it: revoke_reason (ADR 0047 step 5), employer_signup_opened_at (step 8),
            // merchant_applications_opened_at (step 9), email_verification_required (step 10).
            $later = ['organization_memberships' => ['revoke_reason'], 'districts' => ['employer_signup_opened_at', 'merchant_applications_opened_at'], 'users' => ['email_verification_required', 'is_reviewer']][$table] ?? [];
            $expected = array_values(array_diff($columns[$table], in_array($table, self::TABLES, true) ? ['is_demo', ...$later] : $later));
            $actual = $this->withoutRetiredColumns([$table => Schema::getColumnListing($table)])[$table];
            $this->assertEqualsCanonicalizing($expected, $actual, "{$table}: rolling back drops is_demo only");
        }
        $before = $this->rows($tables);

        $this->migrateAgain();
        $this->assertSame($tables, $this->tables());
        $this->assertEquals($columns, $this->columns($tables));
        foreach (self::TABLES as $table) {
            $this->assertGreaterThan(0, DB::table($table)->count(), "{$table} has seeded rows");
            $this->assertSame(0, DB::table($table)->where('is_demo', false)->count(), "{$table}: every existing row is demo");
        }
        $this->assertEquals($before, $this->rows($tables, withoutIsDemo: true), 'Migrating changes nothing but the new column');

        $after = $this->rows($tables);
        (require base_path(self::MIGRATION))->up();
        $this->assertEquals($after, $this->rows($tables), 'Running it again changes nothing');
    }

    public function test_a_row_added_after_the_migration_starts_as_real(): void
    {
        $id = DB::table('bids')->insertGetId(['name' => 'Later BID (synthetic)', 'city' => 'Washington, DC', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertFalse((bool) DB::table('bids')->where('id', $id)->value('is_demo'));

        (require base_path(self::MIGRATION))->up();
        $this->assertFalse((bool) DB::table('bids')->where('id', $id)->value('is_demo'), 'Running it again doesn\'t mark later rows demo');
    }

    public function test_an_empty_database_migrates(): void
    {
        $this->assertSame(0, DB::table('employers')->count());
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'is_demo'), $table);
        }

        $this->rollBackSince(self::MIGRATION);
        $this->migrateAgain();
        $this->assertSame(0, DB::table('merchants')->count());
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

    /** @return array<string, int|list<array<string, mixed>>> the four tables in full, every other table by count */
    private function rows(array $tables, bool $withoutIsDemo = false): array
    {
        return collect($tables)->mapWithKeys(fn ($t) => [$t => in_array($t, self::TABLES, true)
            ? DB::table($t)->orderBy('id')->get()->map(function ($r) use ($withoutIsDemo) {
                $r = (array) $r;
                unset($r['bid_id']);   // comes and goes with ADR 0047 step 11 part B; its own test checks it
                if ($withoutIsDemo) {
                    // Later migrations' columns (ADR 0047 steps 8 and 9), back with migrateAgain.
                    unset($r['is_demo'], $r['employer_signup_opened_at'], $r['merchant_applications_opened_at']);
                    $r = array_diff_key($r, self::LATER_COLUMNS);
                }

                return $r;
            })->all()
            : DB::table($t)->count()])->all();
    }
}
