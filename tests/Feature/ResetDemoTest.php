<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\DemoResetter;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

class ResetDemoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-20 12:00', 'America/New_York'));
        $this->seed(DatabaseSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_reset_restores_seeded_demo_data_and_leaves_other_tables_alone(): void
    {
        // Non-demo data that must survive the reset.
        $user = User::factory()->create();
        DB::table('cache')->insert(['key' => 'keep-me', 'value' => 'x', 'expiration' => 0]);
        DB::table('sessions')->insert(['id' => 'keep-me', 'payload' => 'x', 'last_activity' => 0]);

        $seeded = $this->demoState();

        // Make a held redemption during the "demo".
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(95, 'hold', 'Full balance.'));
        $deli = Merchant::where('name', 'Press Room Deli')->firstOrFail();
        $this->signIn(Role::Employee);
        $this->post('/employee/redeem', ['merchant_id' => $deli->id, 'amount' => '120']);
        $this->assertSame(0, Employee::orderBy('id')->firstOrFail()->balanceCents());
        $this->assertSame($seeded['redemptions'] + 1, Redemption::count());

        $this->signIn(Role::BidAdmin);
        $this->followingRedirects()
            ->post('/bid-admin/reset', ['confirmed' => Confirmations::RESET_DEMO])
            ->assertOk()
            ->assertSee('Demo data has been reset')
            ->assertDontSee('Full balance.');

        // Seeded state is back, exactly once: same rows, same balances.
        $this->assertSame($seeded, $this->demoState());
        $this->assertSame(0, Redemption::where('status', Redemption::STATUS_UNDER_REVIEW)->count());
        $this->assertSame(DatabaseSeeder::ENROLLED, Employee::count());
        $this->assertSame(8, Merchant::count());
        $this->assertSame(12000, Employee::orderBy('id')->firstOrFail()->balanceCents());

        // Non-demo tables untouched.
        $this->assertTrue(User::whereKey($user->id)->exists());
        $this->assertTrue(DB::table('cache')->where('key', 'keep-me')->exists());
        $this->assertTrue(DB::table('sessions')->where('id', 'keep-me')->exists());
    }

    public function test_reset_only_ever_clears_the_demo_tables(): void
    {
        // Adding a table here (users, sessions, feedback...) would let Reset
        // demo delete real data. Change this list only on purpose. The
        // correction tables (ADR 0028) are demo data like the ledger. The
        // partnership tables (ADR 0031) point at bids, which a reset clears,
        // so the demo partnership is reset with them. Applications point at
        // merchants: Reset demo clears them too and restores the two samples.
        // The demo activity generator's log (ADR 0032) points at redemptions
        // and purchases, so it goes with them (Reset demo is local only).
        // Solvency check results (ADR 0033) describe the demo's ledger, so they go too.
        // Sweeps (ADR 0034) have ledger lines, so they go with the ledger. The
        // operating account record never does: like merchants' Stripe ids, it is kept.
        // BID program fee payments (ADR 0044) have ledger lines, so they go with the ledger;
        // the district and its change log (district_program_changes) never do.
        // Changes made in the Stripe Dashboard (ADR 0051) have ledger lines and point at purchases and
        // payouts, so they go with them, and so do the daily check's results.
        // The credit opt-out log (ADR 0046) points at employees, which a reset clears, so it goes with them.
        // Invitations (ADR 0047 step 6) point at employers and roster rows, so they go with them.
        // Groups and the log of who left (ADR 0061) point at employers and employees.
        $this->assertSame(
            ['form_submissions', 'employer_application_events', 'employer_applications', 'employer_terms_acceptances', 'invitations', 'money_checks', 'solvency_checks', 'demo_activity_actions', 'demo_activity_days', 'merchant_application_checks', 'merchant_application_statements', 'merchant_application_events', 'merchant_applications', 'merchant_change_requests', 'merchant_status_changes', 'partnership_changes', 'partnerships', 'pay_codes', 'credit_opt_out_changes', 'credit_ledger_entries', 'stripe_shortfall_settlements', 'stripe_movements', 'stripe_changes', 'operating_sweeps', 'bid_program_fee_payments', 'correction_actions', 'correction_items', 'corrections', 'redemption_decisions', 'payout_repayments', 'merchant_payouts', 'redemption_items', 'payroll_corrections', 'credit_allocations', 'credit_purchases', 'redemptions', 'merchant_products', 'merchants', 'employee_leaving_changes', 'employees', 'employee_groups', 'employers', 'bids'],
            DemoResetter::DEMO_TABLES,
        );
        $this->assertNotContains('operating_accounts', DemoResetter::DEMO_TABLES);
        $this->assertNotContains('district_program_changes', DemoResetter::DEMO_TABLES);
        $this->assertNotContains('districts', DemoResetter::DEMO_TABLES);
    }

    public function test_admin_view_has_the_reset_button(): void
    {
        $this->signIn(Role::BidAdmin);
        $this->get('/bid-admin')
            ->assertOk()
            ->assertSee('Reset demo')
            ->assertSee(route('bid-admin.reset'), false);
    }

    public static function admins(): array
    {
        return ['BID admin' => [Role::BidAdmin], 'platform admin' => [Role::PlatformAdmin]];
    }

    #[DataProvider('admins')]
    public function test_reset_is_refused_and_hidden_when_switched_off(Role $role): void
    {
        config(['demo.reset_enabled' => false]);
        $seeded = $this->demoState();

        $this->signIn($role);
        $this->post('/bid-admin/reset')->assertForbidden();
        $this->get('/bid-admin')->assertOk()
            ->assertDontSee(route('bid-admin.reset'), false)
            ->assertDontSee('Reset demo');

        $this->assertSame($seeded, $this->demoState());
    }

    #[DataProvider('admins')]
    public function test_reset_is_never_allowed_in_production_even_if_the_setting_is_on(Role $role): void
    {
        $user = User::factory()->role($role)->create();
        $this->assertTrue(Gate::forUser($user)->allows('reset-demo'));

        // Checked on the gate itself, so production-only middleware can't be
        // what refuses. The setting is forced on to prove the gate still says no.
        $this->app['env'] = 'production';
        config(['demo.reset_enabled' => true]);

        $this->assertTrue(Gate::forUser($user)->denies('reset-demo'));
    }

    public function test_the_setting_is_on_only_in_local_and_testing(): void
    {
        $this->assertTrue(config('demo.reset_enabled'));
        $source = file_get_contents(config_path('demo.php'));
        $this->assertStringContainsString("'reset_enabled' => in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)", $source);
        $this->assertStringNotContainsString("env('DEMO_RESET", $source);
    }

    public function test_reset_requires_post(): void
    {
        $this->signIn(Role::BidAdmin);
        $redemptions = Redemption::count();
        $this->get('/bid-admin/reset')->assertMethodNotAllowed();
        $this->assertSame($redemptions, Redemption::count());
    }

    /**
     * Row counts per demo table and every balance, with ids left out (MySQL
     * keeps counting ids up after a reset).
     *
     * @return array<string, mixed>
     */
    private function demoState(): array
    {
        return [
            'redemptions' => Redemption::count(),
            'tables' => collect(DemoResetter::DEMO_TABLES)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all(),
            'employees' => Employee::orderBy('id')->get()->map(fn ($e) => [$e->display_name, $e->balanceCents()])->all(),
            'merchants' => Merchant::orderBy('id')->get()->map(fn ($m) => [$m->name, $m->payableCents()])->all(),
            'employer' => Employer::firstOrFail()->balanceCents(),
        ];
    }
}
