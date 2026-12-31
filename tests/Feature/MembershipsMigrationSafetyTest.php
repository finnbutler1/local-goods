<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoAccountSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrations;
use Tests\TestCase;
use Throwable;

/**
 * The memberships migration (ADR 0047 step 1) runs on the live RDS database.
 * It only adds organization_memberships and fills it from today's links; it
 * stops before changing anything when an employer admin can't be linked for
 * sure. Rolling it back and running it again changes no other table or row,
 * and running the backfill twice adds nothing. Runs on SQLite and in CI's
 * MySQL job.
 */
class MembershipsMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;

    private const MIGRATION = 'database/migrations/2026_12_11_000001_create_organization_memberships.php';

    private function seedTheDemoWithLogins(): void
    {
        foreach (['platform_admin', 'bid_admin', 'employer_admin', 'employee', 'merchant'] as $role) {
            config(["demo.accounts.{$role}.password" => 'fake-demo-password-not-a-real-one']);
        }
        $this->seed(DatabaseSeeder::class);
        (new DemoAccountSeeder)->run();
    }

    public function test_it_only_adds_the_memberships_table_and_backfills_every_login(): void
    {
        $this->seedTheDemoWithLogins();
        $tablesWith = $this->tables();
        // Tables made by later migrations (invitations, ADR 0047 step 6; employer sign-up, step 8; email, step 10) go with the rollback too, empty.
        $later = ['invitations', 'district_signup_changes', 'employer_application_events', 'employer_applications', 'employer_terms_acceptances', 'contact_replies', 'email_opt_outs', 'email_sends', 'money_checks', 'payout_repayments', 'form_submissions', 'payment_limit_changes', 'alert_emails', 'alert_problems', 'app_errors', 'alert_state', 'admin_audit_events', ...self::MERCHANT_CHECK_TABLES, ...self::EMPLOYER_MONTH_TABLES, 'payroll_corrections', 'stripe_changes', 'stripe_movements', 'stripe_shortfall_settlements'];
        $others = array_values(array_diff($tablesWith, ['organization_memberships', 'migrations', ...$later]));
        $rows = $this->otherRows($others);

        // Back before ADR 0047 step 11 part B, so users.role is filled from the memberships, as live had it.
        $this->withRetiredColumns();
        DB::table('organization_memberships')->delete();   // as on live: the table arrives empty, the backfill fills it
        $this->rollBackSince(self::MIGRATION);
        $expected = $this->expected();   // from users.role, which part B drops again below
        $expectedGone = [...$later, 'organization_memberships'];
        sort($expectedGone);
        $this->assertSame($expectedGone, array_values(array_diff($tablesWith, $this->tables())));
        $this->assertEquals($rows, $this->otherRows($others), 'Rolling back changes no other row');

        $this->migrateAgain();
        $this->assertSame($tablesWith, $this->tables());
        $this->assertEquals($rows, $this->otherRows($others), 'Migrating changes no other row');

        $memberships = $this->memberships();
        $this->assertSame($expected, $memberships);
        $this->assertSame(0, DB::table('organization_memberships')->join('users', 'users.id', '=', 'organization_memberships.user_id')
            ->where('users.is_reviewer', true)->count(), 'Judges get no membership');
        $this->assertSame(0, DB::table('organization_memberships')->whereNotNull('revoked_at')->orWhereNotNull('created_by_user_id')->count());

        $this->withRetiredColumns();   // the backfill reads users.role, which part B dropped
        $migration = require base_path(self::MIGRATION);
        $this->assertSame(0, $migration->backfill(), 'Running the backfill again adds nothing');
        $this->assertSame($memberships, $this->memberships());
    }

    public function test_it_stops_before_changing_anything_when_there_is_more_than_one_employer(): void
    {
        $this->seedTheDemoWithLogins();
        $this->rollBackSince(self::MIGRATION);
        // Query builder: the schema is from before later migrations (is_demo), which the model now writes.
        DB::table('employers')->insert(['bid_id' => DB::table('bids')->value('id'), 'name' => 'Second Employer (synthetic)', 'monthly_allowance_cents' => 1000,
            'staff_count' => 5, 'created_at' => now(), 'updated_at' => now()]);

        try {
            Artisan::call('migrate', ['--force' => true]);
            $this->fail('The migration should refuse to guess an employer.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('found 2 employers, expected exactly 1. Nothing was changed.', $e->getMessage());
        }

        $this->assertFalse(Schema::hasTable('organization_memberships'), 'No table is left behind');
    }

    /** @return list<string> "user:type:organization:role", sorted */
    private function memberships(): array
    {
        return DB::table('organization_memberships')->get()
            ->map(fn ($m) => "{$m->user_id}:{$m->organization_type}:".($m->organization_id ?? '-').":{$m->role}")
            ->sort()->values()->all();
    }

    /** What today's links say, worked out independently of the migration. */
    private function expected(): array
    {
        $employer = DB::table('employers')->value('id');
        $district = DB::table('districts')->where('slug', config('districts.default_slug'))->value('id');
        $out = [];

        foreach (DB::table('users')->orderBy('id')->get() as $u) {
            $out = [...$out, ...match ($u->role) {
                'platform_admin' => ["{$u->id}:platform:-:platform_admin"],
                'bid_admin' => ["{$u->id}:district:{$district}:bid_admin"],
                'employer_admin' => ["{$u->id}:employer:{$employer}:employer_admin"],
                'employee' => DB::table('employees')->where('user_id', $u->id)->pluck('employer_id')->map(fn ($e) => "{$u->id}:employer:{$e}:employee")->all(),
                'merchant' => DB::table('merchants')->where('user_id', $u->id)->pluck('id')->map(fn ($m) => "{$u->id}:merchant:{$m}:merchant")->all(),
                default => [],
            }];
        }
        sort($out);

        $this->assertCount(5, $out, 'One per demo login: platform, BID, HR, Jordan, Farragut Grind');

        return $out;
    }

    /** @return list<string> */
    private function tables(): array
    {
        $names = array_map(fn ($t) => is_array($t) ? $t['name'] : $t, Schema::getTables());
        sort($names);

        return $names;
    }

    /** @return array<string, int> */
    private function otherRows(array $tables): array
    {
        return collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }
}
