<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Middleware\ResolveMembership;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * ADR 0047 step 5: every role page needs an active membership, and the
 * current membership's role (not users.role) decides which pages open.
 * Judges keep their read-only "view as" with no membership.
 */
class MembershipEnforcementTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SeedsOnAFixedDate;

    private const HOMES = [
        'platform_admin' => '/admin',
        'bid_admin' => '/bid-admin/home',
        'employer_admin' => '/employer',
        'employee' => '/employee',
        'merchant' => '/merchant',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_every_role_but_the_judge_is_enforced(): void
    {
        $this->assertSame(array_values(array_filter(Role::cases(), fn (Role $r) => $r !== Role::Judge)), ResolveMembership::ENFORCED_ROLES);
    }

    /** A login of $role with its record (wallet, shop) but no membership. */
    private function bare(Role $role): User
    {
        $user = User::factory()->role($role)->withoutMembership()->create(['name' => 'Bare Login '.$role->value]);
        if ($role === Role::Employee) {
            Employee::create(['employer_id' => Employer::orderBy('id')->value('id'), 'display_name' => 'Bare Login Employee', 'user_id' => $user->id]);
        }
        if ($role === Role::Merchant) {
            Merchant::whereNull('user_id')->orderBy('id')->first()->update(['user_id' => $user->id]);
        }

        return $user;
    }

    public function test_a_login_with_no_membership_gets_the_plain_page_on_its_home(): void
    {
        foreach (self::HOMES as $role => $uri) {
            $user = $this->bare(Role::from($role));
            $this->actingAsWithoutMembership($user)->get($uri)->assertForbidden()
                ->assertSee("You're not linked to an organization yet", false)
                ->assertDontSee('Meridian Policy Group');
            $this->actingAsWithoutMembership($user)->get('/dashboard')->assertForbidden()
                ->assertSee("You're not linked to an organization yet", false);
            // Its own account pages still open.
            $this->actingAsWithoutMembership($user)->get('/account')->assertOk();
        }
    }

    public function test_a_removed_membership_ends_access_on_the_next_request_for_every_role(): void
    {
        foreach (self::HOMES as $role => $uri) {
            $user = $this->signIn(Role::from($role));
            $this->get($uri)->assertOk();

            OrganizationMembership::where('user_id', $user->id)->update(['revoked_at' => now()]);

            $this->get($uri)->assertForbidden()->assertSee('Your access has ended');
            $this->assertGuest();
        }
    }

    public function test_the_current_membership_decides_not_users_role(): void
    {
        // Stored as an HR admin, but the only membership is an employee one.
        $user = $this->bare(Role::Employee);
        $user->forceFill(['role' => Role::EmployerAdmin])->save();
        OrganizationMembership::ensure($user, Role::Employee, Employer::orderBy('id')->first());

        $this->actingAs($user)->get('/employee')->assertOk();
        $this->actingAs($user)->get('/employer')->assertForbidden()->assertDontSee('Meridian Policy Group');
        $this->get('/dashboard')->assertRedirect(route('employee.wallet'));
    }

    public function test_one_membership_lands_on_its_home_with_no_choice_page(): void
    {
        foreach (self::HOMES as $role => $uri) {
            $this->signIn(Role::from($role));
            $this->get('/dashboard')->assertRedirect(route(Role::from($role)->dashboardRoute()));
            $this->get('/choose')->assertRedirect(route(Role::from($role)->dashboardRoute()));
        }
    }

    public function test_judges_keep_their_read_only_view_as_with_no_membership(): void
    {
        $judge = User::factory()->role(Role::Judge)->create();

        foreach (['/bid-admin/home', '/employer', '/employee', '/merchant'] as $uri) {
            $this->actingAs($judge)->get($uri)->assertOk();
        }
        $this->actingAs($judge)->get('/admin')->assertForbidden();
        $this->actingAs($judge)->get('/dashboard')->assertRedirect(route('judge.dashboard'));
        $this->actingAs($judge)->get('/choose')->assertNotFound();
        $this->actingAs($judge)->post('/choose', ['membership_id' => 1])->assertForbidden();
        $this->assertSame(0, $judge->memberships()->count());
    }
}
