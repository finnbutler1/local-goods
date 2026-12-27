<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\OrganizationMembership;
use App\Support\CurrentOrganization;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SweepsPages;
use Tests\Concerns\TwoTenants;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/**
 * One sign-in, several memberships (ADR 0047 §5, step 5): /choose after
 * sign-in, the Account menu's "Switch to …", and each side seeing only its
 * own organization's data (the two-tenant fixture's markers).
 */
class MembershipSwitchTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate, SweepsPages, TwoTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();
    }

    /** Tenant A's HR admin who is also an employee of the same employer. */
    private function hrAndEmployee(): array
    {
        $user = $this->tenantUser('A', Role::EmployerAdmin);
        $employer = $this->tenants['A']['employer'];
        $employee = Employee::create(['employer_id' => $employer->id, 'display_name' => 'Hr Alsoemployee', 'user_id' => $user->id]);
        $hr = OrganizationMembership::where('user_id', $user->id)->where('role', Role::EmployerAdmin->value)->firstOrFail();
        $wallet = OrganizationMembership::ensure($user, Role::Employee, $employer);

        return [$user, $hr, $wallet, $employee];
    }

    /** Tenant A's BID admin who also runs tenant B's merchant. */
    private function bidAdminAndMerchant(): array
    {
        $user = $this->tenantUser('A', Role::BidAdmin);
        $merchant = $this->tenants['B']['merchant'];
        $merchant->update(['user_id' => $user->id]);
        $bid = OrganizationMembership::where('user_id', $user->id)->where('role', Role::BidAdmin->value)->firstOrFail();
        $shop = OrganizationMembership::ensure($user, Role::Merchant, $merchant);

        return [$user, $bid, $shop];
    }

    private function choose(OrganizationMembership $m)
    {
        return $this->post('/choose', ['membership_id' => $m->id]);
    }

    public function test_two_memberships_go_to_choose_after_sign_in_and_the_choice_opens_its_home(): void
    {
        [$user, $hr, $wallet] = $this->hrAndEmployee();

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('choose'));
        $page = $this->get('/choose')->assertOk()
            ->assertSee('Choose where to go')
            ->assertSee('Your sign-in belongs to more than one organization.')
            ->assertSee($this->tenants['A']['employer']->name)->assertSee('Employer admin')->assertSee('Employee');
        $this->assertSame(2, substr_count($page->getContent(), 'data-membership-choice='));

        $this->choose($wallet)->assertRedirect(route('employee.wallet'))
            ->assertSessionHas(CurrentOrganization::SESSION_KEY, $wallet->id)
            ->assertSessionHas('status', 'Now working as Employee at '.$this->tenants['A']['employer']->name.'.');
        $this->get('/employee')->assertOk();

        // Acting as the employee, the HR page asks to switch and shows nothing of it.
        $this->get('/employer')->assertForbidden()->assertSee('Switch to open this page')
            ->assertSee('data-membership-choice="'.$hr->id.'"', false)->assertDontSee(self::MARKER_A.'PUR1');

        // The Account menu offers the other one only.
        $menu = $this->get('/employee')->assertOk()->getContent();
        $this->assertStringContainsString('data-switch-membership="'.$hr->id.'"', $menu);
        $this->assertStringNotContainsString('data-switch-membership="'.$wallet->id.'"', $menu);
        $this->assertStringContainsString('Switch to '.e($this->tenants['A']['employer']->name).' (Employer admin)', $menu);

        $this->choose($hr)->assertRedirect(route('employer.dashboard'));
        $this->get('/employer')->assertOk()->assertSee(self::MARKER_A.'PUR1');
        $this->get('/employee')->assertForbidden()->assertSee('Switch to open this page');
    }

    public function test_after_choosing_it_returns_to_the_page_that_asked(): void
    {
        [$user, $hr] = $this->hrAndEmployee();

        $this->actingAs($user)->get('/employer/payroll.csv')->assertRedirect(route('choose'));
        $this->choose($hr)->assertRedirect(url('/employer/payroll.csv'));

        // A page the chosen role can't open isn't used: its home instead.
        [, , $wallet] = [null, null, OrganizationMembership::where('user_id', $user->id)->where('role', 'employee')->first()];
        $this->withSession(['url.intended' => url('/employer')])->choose($wallet)->assertRedirect(route('employee.wallet'));
        $this->withSession(['url.intended' => 'https://elsewhere.example.test/employer'])->choose($hr)->assertRedirect(route('employer.dashboard'));
    }

    public function test_each_side_sees_only_its_own_organization(): void
    {
        [$user, $bid, $shop] = $this->bidAdminAndMerchant();

        $this->actingAs($user)->get('/merchant')->assertRedirect(route('choose'));

        $this->choose($bid);
        $fraudReview = $this->get('/bid-admin')->assertOk()->getContent();
        $this->assertSame([], $this->markedIn($fraudReview, 'B'), 'Acting for district A shows nothing of tenant B');
        $this->get('/merchant')->assertForbidden()->assertDontSee(self::MARKER_B.' Shop');

        $this->choose($shop);
        $this->get('/merchant')->assertOk()->assertSee($this->tenants['B']['merchant']->name);
        $this->assertSame([], $this->markedIn($this->get('/merchant')->getContent(), 'A'), 'Acting for the shop shows nothing of tenant A');
        $this->get('/bid-admin')->assertForbidden()->assertDontSee(self::MARKER_A);
    }

    public function test_only_your_own_active_membership_can_be_chosen(): void
    {
        [$user, $hr, $wallet] = $this->hrAndEmployee();
        $someoneElse = OrganizationMembership::where('user_id', $this->tenantUser('B', Role::EmployerAdmin)->id)->firstOrFail();

        $this->actingAs($user)->choose($hr);
        $this->post('/choose', ['membership_id' => $someoneElse->id])->assertNotFound();
        $this->assertSame($hr->id, session(CurrentOrganization::SESSION_KEY), 'The session is unchanged');
        $this->post('/choose', ['membership_id' => 'not-a-number'])->assertSessionHasErrors('membership_id');

        // A forged session value is ignored and dropped.
        $this->withSession([CurrentOrganization::SESSION_KEY => $someoneElse->id])->get('/employer')
            ->assertRedirect(route('choose'))->assertSessionMissing(CurrentOrganization::SESSION_KEY);

        // A removed membership can't be chosen, and a chosen one that is removed is dropped.
        $wallet->forceFill(['revoked_at' => now()])->save();
        $this->post('/choose', ['membership_id' => $wallet->id])->assertNotFound();
        $this->withSession([CurrentOrganization::SESSION_KEY => $wallet->id])->get('/employer')->assertOk();
        $this->assertNull(session(CurrentOrganization::SESSION_KEY));
        $this->get('/employee')->assertForbidden()->assertDontSee('Switch to open this page');
    }

    public function test_one_membership_shows_no_switcher_and_a_new_sign_in_forgets_the_choice(): void
    {
        $solo = $this->tenantUser('B', Role::Employee);
        $this->assertStringNotContainsString('data-switch-membership=', $this->actingAs($solo)->get('/employee')->assertOk()->getContent());

        [$user, $hr] = $this->hrAndEmployee();
        $user->forceFill(['password' => bcrypt('not-a-real-password-123'), 'two_factor_recovery_codes' => encrypt('["fake-recovery-code-one"]')])->save();
        $this->post('/logout');
        $this->withSession([CurrentOrganization::SESSION_KEY => $hr->id])
            ->post('/login', ['email' => $user->email, 'password' => 'not-a-real-password-123'])->assertRedirect(route('two-factor.login'));
        $this->post('/two-factor-challenge', ['recovery_code' => 'fake-recovery-code-one'])->assertRedirect('/dashboard');
        $this->assertNull(session(CurrentOrganization::SESSION_KEY));
        $this->get('/dashboard')->assertRedirect(route('choose'));
    }

    public function test_the_choose_page_passes_the_accessibility_audit(): void
    {
        [$user] = $this->hrAndEmployee();
        $html = $this->actingAs($user)->get('/choose')->assertOk()->getContent();

        $this->assertSame([], AccessibilityAudit::problems($html), 'Problems on /choose');
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('aria-label="Your organizations"', $html);
    }

    /** @return list<string> the other tenant's marked strings in $html, leaving out the Account menu's "Switch to …" (the login's own other organization) */
    private function markedIn(string $html, string $tenant): array
    {
        $html = (string) preg_replace('/<button[^>]*data-switch-membership=[^>]*>.*?<\/button>/s', '', $html);
        $found = [];
        foreach (self::markerPatterns($tenant) as $pattern) {
            if (preg_match_all($pattern, strip_tags($html), $m)) {
                array_push($found, ...$m[0]);
            }
        }

        return $found;
    }
}
