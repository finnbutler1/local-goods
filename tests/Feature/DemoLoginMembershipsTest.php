<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\District;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\DemoResetter;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR 0047 step 1: demo:seed-accounts (every deploy) gives each demo login
 * its membership, once, whichever order the accounts and the demo data are
 * seeded in; Reset demo (local only) re-links the employer and merchant
 * logins to the rows it recreates. The shared logins' restrictions
 * (DemoLogins) are unchanged.
 */
class DemoLoginMembershipsTest extends TestCase
{
    use RefreshDatabase;

    private const ROLES = ['platform_admin', 'bid_admin', 'employer_admin', 'employee', 'merchant'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ROLES as $role) {
            config(["demo.accounts.{$role}.password" => 'fake-demo-password-not-a-real-one']);
        }
    }

    /** @return array<string, string> role => organization name */
    private function memberships(): array
    {
        return collect(self::ROLES)->mapWithKeys(function (string $role) {
            $user = User::where('email', config("demo.accounts.{$role}.email"))->firstOrFail();
            $rows = OrganizationMembership::where('user_id', $user->id)->active()->get();
            $this->assertCount(1, $rows, "{$role}: one membership");
            $this->assertSame($role, $rows[0]->role->value);

            return [$role => $rows[0]->organizationName()];
        })->all();
    }

    private function expected(): array
    {
        return [
            'platform_admin' => 'Local Goods', 'bid_admin' => 'Golden Triangle BID', 'employer_admin' => 'Meridian Policy Group',
            'employee' => 'Meridian Policy Group', 'merchant' => config('demo.accounts.merchant.business'),
        ];
    }

    public function test_accounts_first_then_data_and_running_again_adds_nothing(): void
    {
        // A fresh install: the district row comes from a migration, the employer and merchant not yet.
        (new DemoAccountSeeder)->run();
        $this->assertEqualsCanonicalizing(['platform', 'district'], OrganizationMembership::pluck('organization_type')->all());

        $this->seed(DatabaseSeeder::class);
        (new DemoAccountSeeder)->run();
        (new DemoAccountSeeder)->run();

        $this->assertSame($this->expected(), $this->memberships());
    }

    public function test_data_first_then_accounts_and_the_dashboards_open(): void
    {
        $this->seed(DatabaseSeeder::class);
        (new DemoAccountSeeder)->run();

        $this->assertSame($this->expected(), $this->memberships());
        $hr = User::where('email', config('demo.accounts.employer_admin.email'))->firstOrFail();
        $this->actingAs($hr)->get('/employer')->assertOk()->assertSee('Meridian Policy Group');

        // ADR 0047 step 2: the BID demo login's district membership opens every BID page, its BID runs that district.
        $bid = User::where('email', config('demo.accounts.bid_admin.email'))->firstOrFail();
        auth()->logout();
        $this->post('/login', ['email' => $bid->email, 'password' => 'fake-demo-password-not-a-real-one'])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertRedirect(route('bid-admin.home'));
        $this->assertSame('Golden Triangle', District::where('slug', config('districts.default_slug'))->firstOrFail()->bid->name);
        foreach (['/bid-admin/home', '/bid-admin', '/bid-admin/applications', '/bid-admin/impact', '/bid-admin/participation', '/bid-admin/partnership', '/bid-admin/program-fee', '/bid-admin/merchants', '/where-the-money-is'] as $uri) {
            $this->actingAs($bid)->get($uri)->assertOk()->assertDontSee("You're not linked to an organization yet", false)->assertDontSee('data-viewing-district', false);
        }
        $this->actingAs($bid)->get('/bid-admin/impact.csv')->assertOk()->assertDownload('golden-triangle-impact-'.now()->setTimezone(config('fraud.timezone'))->format('Y-m-d').'.csv');
    }

    public function test_reset_demo_relinks_the_employer_and_merchant_logins(): void
    {
        $this->seed(DatabaseSeeder::class);
        (new DemoAccountSeeder)->run();

        app(DemoResetter::class)->reset();

        $this->assertSame($this->expected(), $this->memberships());
        $this->assertSame(0, OrganizationMembership::whereIn('organization_type', ['employer', 'merchant'])
            ->whereRaw('organization_id not in (select id from employers) and organization_id not in (select id from merchants)')->count());
        $hr = User::where('email', config('demo.accounts.employer_admin.email'))->firstOrFail();
        $this->actingAs($hr)->get('/employer')->assertOk()->assertSee('Meridian Policy Group');
        $this->assertSame(Role::EmployerAdmin, $hr->role, 'users.role is unchanged');
    }
}
