<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Bid;
use App\Models\CreditPurchase;
use App\Models\District;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Support\CurrentOrganization;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Concerns\DuringJudging;
use Tests\TestCase;

/**
 * ADR 0047 steps 1 and 2: the employer pages take "my employer", and the
 * BID pages "my district", from the login's membership, re-checked on every
 * request (CurrentOrganization, ResolveMembership). Judges keep their
 * read-only view of the demo employer and the demo district; the platform
 * admin is global on lists and sees the demo district on one-district pages.
 */
class CurrentOrganizationTest extends TestCase
{
    use DuringJudging, RefreshDatabase;

    private Employer $meridian;

    private Employer $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->meridian = Employer::where('name', 'Meridian Policy Group')->firstOrFail();
        $this->second = Employer::create(['bid_id' => Bid::orderBy('id')->value('id'), 'district_id' => $this->meridian->district_id,
            'name' => 'Second Employer Synthetic', 'monthly_allowance_cents' => 2500, 'staff_count' => 12]);
    }

    private function hrAdmin(Employer ...$employers): User
    {
        $user = User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create();
        foreach ($employers as $employer) {
            OrganizationMembership::ensure($user, Role::EmployerAdmin, $employer);
        }

        return $user;
    }

    public function test_one_membership_is_the_employer_on_the_dashboard(): void
    {
        $this->actingAs($this->hrAdmin($this->second))->get('/employer')
            ->assertOk()->assertSee('Second Employer Synthetic')->assertDontSee('Meridian Policy Group');
    }

    public function test_with_two_the_session_choice_wins_otherwise_choose_where_to_go(): void
    {
        $user = $this->hrAdmin($this->meridian, $this->second);
        $current = app(CurrentOrganization::class);

        // Step 5: with two and no choice, a role page asks first.
        $this->actingAs($user)->get('/employer')->assertRedirect(route('choose'));

        $chosen = OrganizationMembership::where('user_id', $user->id)->where('organization_id', $this->second->id)->value('id');
        $this->withSession([CurrentOrganization::SESSION_KEY => $chosen])->get('/employer')
            ->assertOk()->assertSee('Second Employer Synthetic');

        // A chosen id that isn't the user's (or is revoked) is ignored.
        $someoneElse = OrganizationMembership::ensure(User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create(), Role::EmployerAdmin, $this->second);
        $current->forget();
        $this->withSession([CurrentOrganization::SESSION_KEY => $someoneElse->id])->get('/employer')
            ->assertRedirect(route('choose'))->assertSessionMissing(CurrentOrganization::SESSION_KEY);
        $this->assertSame($this->meridian->id, $current->current($user)->organization_id, 'Outside a role page: the default, lowest id');
    }

    public function test_no_membership_gets_the_plain_not_linked_page_and_no_employer_data(): void
    {
        $user = User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create();

        foreach (['/employer', '/employer/payroll.csv'] as $uri) {
            $this->actingAsWithoutMembership($user)->get($uri)->assertForbidden()
                ->assertSee("You're not linked to an organization yet", false)
                ->assertDontSee('Meridian Policy Group')->assertDontSee('Second Employer Synthetic');
        }

        $before = CreditPurchase::where('employer_id', $this->meridian->id)->count();
        $this->actingAsWithoutMembership($user)->post('/employer/purchases', ['purchase_amount' => '100.00'])->assertForbidden();
        $this->assertSame($before, CreditPurchase::where('employer_id', $this->meridian->id)->count());

        // Pages without an enforced role are unchanged (step 1 enforces only the employer pages).
        $this->actingAs($user)->get('/account')->assertOk();
    }

    public function test_a_revoked_membership_ends_access_on_the_next_request(): void
    {
        $user = $this->hrAdmin($this->meridian);
        $this->actingAs($user)->get('/employer')->assertOk();

        OrganizationMembership::where('user_id', $user->id)->update(['revoked_at' => now()]);

        $this->get('/employer')->assertForbidden()->assertSee('Your access has ended');
        $this->assertGuest();
        $this->get('/employer')->assertRedirect('/login');
    }

    public function test_one_revoked_of_two_leaves_the_other(): void
    {
        $user = $this->hrAdmin($this->meridian, $this->second);
        OrganizationMembership::where('user_id', $user->id)->where('organization_id', $this->meridian->id)->update(['revoked_at' => now()]);

        $this->actingAs($user)->get('/employer')->assertOk()->assertSee('Second Employer Synthetic');
        $this->assertAuthenticatedAs($user);
    }

    public function test_judges_view_the_demo_employer_read_only_without_a_membership(): void
    {
        $judge = User::factory()->role(Role::Judge)->create();
        $this->assertSame(0, $judge->memberships()->count());

        $this->actingAs($judge)->get('/employer')->assertOk()->assertSee('Meridian Policy Group')->assertDontSee('Second Employer Synthetic');
        $this->actingAs($judge)->get('/employer/payroll.csv')->assertOk();

        $before = CreditPurchase::where('employer_id', $this->meridian->id)->count();
        $this->actingAs($judge)->post('/employer/purchases', ['purchase_amount' => '100.00'])->assertForbidden();
        $this->assertSame($before, CreditPurchase::where('employer_id', $this->meridian->id)->count());
    }

    public function test_a_membership_matches_its_role_and_is_never_duplicated_or_deleted(): void
    {
        $user = $this->hrAdmin($this->meridian);
        $this->assertSame(OrganizationMembership::ensure($user, Role::EmployerAdmin, $this->meridian)->id,
            OrganizationMembership::where('user_id', $user->id)->value('id'), 'ensure() reuses the row');

        $admin = User::factory()->role(Role::PlatformAdmin)->create();
        OrganizationMembership::ensure($admin, Role::PlatformAdmin, null);
        OrganizationMembership::ensure($admin, Role::PlatformAdmin, null);
        $this->assertSame(1, $admin->memberships()->count(), 'One platform row, although the unique index allows null twice');

        $this->expectException(LogicException::class);
        OrganizationMembership::where('user_id', $user->id)->first()->delete();
    }

    private function bidAdmin(District ...$districts): User
    {
        $user = User::factory()->role(Role::BidAdmin)->withoutMembership()->create();
        foreach ($districts as $district) {
            OrganizationMembership::ensure($user, Role::BidAdmin, $district);
        }

        return $user;
    }

    private function secondDistrict(): District
    {
        $geojson = (string) District::where('slug', config('districts.default_slug'))->value('boundary_geojson');

        return District::create(['name' => 'Second District Synthetic', 'slug' => 'second-synthetic', 'boundary_geojson' => $geojson,
            'boundary_sha256' => hash('sha256', $geojson), 'description' => 'Synthetic second district.', 'source_name' => 'Synthetic', 'source_url' => 'https://example.test/second',
            'source_edited_on' => '2026-10-01', 'retrieved_on' => '2026-10-01']);
    }

    public function test_a_bid_admin_gets_the_district_of_their_membership(): void
    {
        $second = $this->secondDistrict();
        $user = $this->bidAdmin($second);
        $current = app(CurrentOrganization::class);

        $this->actingAs($user)->get('/bid-admin/home')->assertOk();
        $this->assertTrue($current->district($user)->is($second));
        $this->assertTrue($current->listDistrict($user)->is($second));
        $this->assertTrue($current->pageDistrict($user)->is($second));
        $this->assertNull($current->bid($user), 'No bids row for it: no BID partner');
        $this->assertTrue($current->managesDistrict($user, $second->id));
        $this->assertFalse($current->managesDistrict($user, CurrentOrganization::demoDistrict()->id));
        $this->assertFalse($current->managesDistrict($user, null));
    }

    public function test_a_bid_admin_with_no_district_membership_gets_the_plain_page(): void
    {
        $user = $this->bidAdmin();

        foreach (['/bid-admin/home', '/bid-admin', '/bid-admin/applications', '/bid-admin/impact.csv', '/where-the-money-is'] as $uri) {
            $this->actingAsWithoutMembership($user)->get($uri)->assertForbidden()
                ->assertSee("You're not linked to an organization yet", false)
                ->assertSee('a district, an employer or a shop')
                ->assertDontSee('Meridian Policy Group');
        }
    }

    public function test_a_revoked_district_membership_ends_access_on_the_next_request(): void
    {
        $user = $this->bidAdmin(CurrentOrganization::demoDistrict());
        $this->actingAs($user)->get('/bid-admin/home')->assertOk();

        OrganizationMembership::where('user_id', $user->id)->update(['revoked_at' => now()]);

        $this->get('/bid-admin/home')->assertForbidden()->assertSee('Your access has ended');
        $this->assertGuest();
    }

    public function test_judges_view_the_demo_district_read_only_and_the_platform_admin_is_global(): void
    {
        $demo = CurrentOrganization::demoDistrict();
        $current = app(CurrentOrganization::class);

        $judge = User::factory()->role(Role::Judge)->create();
        $this->actingAs($judge)->get('/bid-admin')->assertOk();
        $this->assertTrue($current->district($judge)->is($demo));
        $this->assertTrue($current->listDistrict($judge)->is($demo));
        $this->assertFalse($current->managesDistrict($judge, $demo->id), 'Judges never act');

        $admin = User::factory()->role(Role::PlatformAdmin)->create();
        $this->assertNull($current->district($admin));
        $this->assertNull($current->listDistrict($admin), 'Lists show every district');
        $this->assertTrue($current->pageDistrict($admin)->is($demo));
        $this->assertTrue($current->viewingDemoAsPlatform($admin));
        $this->assertSame('Golden Triangle', $current->bid($admin)->name);
        $this->assertTrue($current->managesDistrict($admin, $this->secondDistrict()->id));
    }
}
