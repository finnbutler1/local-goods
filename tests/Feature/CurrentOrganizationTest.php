<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Bid;
use App\Models\CreditPurchase;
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
 * ADR 0047 step 1: the employer pages take "my employer" from the login's
 * membership, re-checked on every request (CurrentOrganization,
 * ResolveMembership). Judges keep their read-only view of the demo employer.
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
        $user = User::factory()->role(Role::EmployerAdmin)->create();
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

    public function test_with_two_the_session_choice_wins_otherwise_the_lowest_id(): void
    {
        $user = $this->hrAdmin($this->meridian, $this->second);
        $current = app(CurrentOrganization::class);

        $this->actingAs($user)->get('/employer')->assertOk()->assertSee('Meridian Policy Group');

        $chosen = OrganizationMembership::where('user_id', $user->id)->where('organization_id', $this->second->id)->value('id');
        $this->withSession([CurrentOrganization::SESSION_KEY => $chosen])->get('/employer')
            ->assertOk()->assertSee('Second Employer Synthetic');

        // A chosen id that isn't the user's (or is revoked) is ignored.
        $someoneElse = OrganizationMembership::ensure(User::factory()->role(Role::EmployerAdmin)->create(), Role::EmployerAdmin, $this->second);
        $current->forget();
        $this->withSession([CurrentOrganization::SESSION_KEY => $someoneElse->id])->get('/employer')
            ->assertOk()->assertSee('Meridian Policy Group');
    }

    public function test_no_membership_gets_the_plain_not_linked_page_and_no_employer_data(): void
    {
        $user = User::factory()->role(Role::EmployerAdmin)->create();

        foreach (['/employer', '/employer/payroll.csv'] as $uri) {
            $this->actingAs($user)->get($uri)->assertForbidden()
                ->assertSee("You're not linked to an organization yet", false)
                ->assertDontSee('Meridian Policy Group')->assertDontSee('Second Employer Synthetic');
        }

        $before = CreditPurchase::where('employer_id', $this->meridian->id)->count();
        $this->actingAs($user)->post('/employer/purchases', ['purchase_amount' => '100.00'])->assertForbidden();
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
}
