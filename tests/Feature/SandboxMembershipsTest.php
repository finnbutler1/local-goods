<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\District;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Sandbox\SandboxMerchant;
use App\Services\Sandbox\SandboxRoutes;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/**
 * ADR 0047 step 1 in a "Try it yourself" sandbox: every sandbox login has
 * its membership in the template, so the role bar opens every role's page
 * (the employer's comes from the membership now), and Change merchant moves
 * the merchant login's membership with it. Nothing reaches the live tables.
 * Step 2: the sandbox's BID runs the demo district, so the BID admin's
 * pages show that district's rows.
 */
class SandboxMembershipsTest extends TestCase
{
    use RefreshDatabase, UsesSandboxes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->setUpSandboxes();
    }

    public function test_the_template_gives_every_sandbox_login_its_membership(): void
    {
        $this->startSandbox();

        $memberships = $this->insideSandbox(fn () => OrganizationMembership::with('user')->orderBy('id')->get()
            ->mapWithKeys(fn ($m) => [$m->user->email => [$m->role, $m->organizationName()]])->all());

        $this->assertSame([
            SandboxRoutes::email('employer') => [Role::EmployerAdmin, 'Meridian Policy Group'],
            SandboxRoutes::email('employee') => [Role::Employee, 'Meridian Policy Group'],
            SandboxRoutes::email('merchant') => [Role::Merchant, config('demo.accounts.merchant.business')],
            SandboxRoutes::email('bid_admin') => [Role::BidAdmin, 'Golden Triangle BID'],
            SandboxRoutes::email('reviewer') => [Role::PlatformAdmin, 'Local Goods'],
            // The second demo district's logins (ADR 0047 step 4).
            SandboxRoutes::email('employer', 'larkspur-row') => [Role::EmployerAdmin, 'Tallowbrook Partners'],
            SandboxRoutes::email('employee', 'larkspur-row') => [Role::Employee, 'Tallowbrook Partners'],
            SandboxRoutes::email('merchant', 'larkspur-row') => [Role::Merchant, 'Kettlewhistle Café'],
            SandboxRoutes::email('bid_admin', 'larkspur-row') => [Role::BidAdmin, 'Larkspur Row BID'],
        ], array_slice($memberships, 0, 9));
        // The two demo buildings' (ADR 0062), after every one that was there before; the manager runs both.
        $this->assertSame([Role::Employee, 'The Alderwick'], $memberships[SandboxRoutes::email('resident')]);
        $this->assertSame([Role::EmployerAdmin, 'Fennimore House'], $memberships[SandboxRoutes::email('building_manager')]);
        $this->assertSame(0, DB::table('organization_memberships')->count(), 'Nothing in the live table');
    }

    public function test_the_role_bar_opens_every_role(): void
    {
        $this->startSandbox();
        $this->sandboxGet(route('employer.dashboard'))->assertOk()->assertSee('Meridian Policy Group');
        $this->sandboxGet(route('employer.payroll.csv'))->assertOk();

        foreach (SandboxRoutes::ROLES as $key => [, , $route]) {
            $this->switchRole($key);
            $this->sandboxGet(route($route))->assertOk()->assertDontSee("You're not linked to an organization yet", false);
        }
    }

    public function test_change_merchant_moves_the_membership(): void
    {
        $this->startSandbox();
        $other = $this->insideSandbox(fn () => app(SandboxMerchant::class)->pickable()
            ->first(fn (Merchant $m) => $m->name !== config('demo.accounts.merchant.business')));

        $this->sandboxPost(route('sandbox.role'), ['role' => 'merchant', 'merchant_id' => $other->id])->assertRedirect();
        $this->sandboxGet(route('merchant.dashboard'))->assertOk()->assertSee($other->name);

        $this->insideSandbox(function () use ($other) {
            $login = User::where('email', SandboxRoutes::email('merchant'))->firstOrFail();
            $this->assertSame([$other->id], OrganizationMembership::where('user_id', $login->id)->active()->pluck('organization_id')->all());
        });
    }

    public function test_the_sandbox_bid_runs_the_demo_district_and_its_pages_open(): void
    {
        $this->startSandbox();

        $this->insideSandbox(function () {
            $district = District::where('slug', config('districts.default_slug'))->firstOrFail();
            $this->assertSame('Golden Triangle', $district->bid?->name, 'The sandbox BID runs the demo district');
        });

        $this->switchRole('bid_admin');
        $this->sandboxGet(route('bid-admin.home'))->assertOk();
        $this->sandboxGet(route('bid-admin.dashboard'))->assertOk()->assertSee('Golden Triangle BID')->assertSee(config('demo.accounts.merchant.business'));
        $this->sandboxGet(route('bid-admin.applications'))->assertOk()->assertDontSee("You're not linked to an organization yet", false);
    }
}
