<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations\InvitationRules;
use App\Services\Invitations\Invitations;
use App\Support\DemoLogins;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\TwoTenants;
use Tests\TestCase;

/**
 * Who may invite whom in ADR 0047 step 7: a BID admin invites HR admins of
 * its district's employers and logins for its approved, live merchants; the
 * platform admin also invites BID admins to any district. Tenant A is the
 * seeded Golden Triangle world, tenant B a second district (TwoTenants).
 */
class BidInvitationRulesTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SeedsOnAFixedDate, TwoTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();
    }

    /** A live demo merchant in district A with no login yet. */
    private function shopWithoutLogin(): Merchant
    {
        return Merchant::inDistrict($this->tenants['A']['district'])->approvedAndLive()->whereNull('user_id')->orderBy('id')->firstOrFail();
    }

    public function test_a_bid_admin_invites_hr_admins_and_merchant_logins_in_its_own_district_only(): void
    {
        $a = $this->tenantUser('A', Role::BidAdmin);
        $employerA = $this->tenants['A']['employer'];

        $this->assertTrue(InvitationRules::mayInvite($a, $employerA, Role::EmployerAdmin));
        $this->assertFalse(InvitationRules::mayInvite($a, $employerA, Role::Employee), 'employees are the employer\'s to invite');
        $this->assertTrue(InvitationRules::mayInvite($a, $this->shopWithoutLogin(), Role::Merchant));
        $this->assertFalse(InvitationRules::mayInvite($a, $this->tenants['A']['district'], Role::BidAdmin), 'only the platform admin invites BID admins');

        $this->assertFalse(InvitationRules::mayInvite($a, $this->tenants['B']['employer'], Role::EmployerAdmin));
        $this->assertFalse(InvitationRules::mayInvite($a, $this->tenants['B']['merchant'], Role::Merchant));
        $this->expectException(InvalidArgumentException::class);
        app(Invitations::class)->create($a, $this->tenants['B']['employer'], Role::EmployerAdmin, 'other.hr@example.test');
    }

    public function test_the_wrong_role_for_an_organization_is_refused(): void
    {
        $platform = $this->signIn(Role::PlatformAdmin);
        $shop = $this->shopWithoutLogin();

        $this->assertFalse(InvitationRules::mayInvite($platform, $shop, Role::EmployerAdmin));
        $this->assertFalse(InvitationRules::mayInvite($platform, $this->tenants['A']['district'], Role::Merchant));
        $this->assertFalse(InvitationRules::mayInvite($platform, $this->tenants['A']['employer'], Role::BidAdmin));
    }

    public function test_the_platform_admin_invites_bid_admins_to_any_district_and_everything_else(): void
    {
        $platform = $this->signIn(Role::PlatformAdmin);

        $made = app(Invitations::class)->create($platform, $this->tenants['B']['district'], Role::BidAdmin, 'New.BID@example.test');
        $this->assertSame(OrganizationMembership::TYPE_DISTRICT, $made['invitation']->organization_type);
        $this->assertSame($this->tenants['B']['district']->id, $made['invitation']->organization_id);
        $this->assertSame('new.bid@example.test', $made['invitation']->email);
        $this->assertSame($this->tenants['B']['district']->name, $made['invitation']->organizationName());

        $this->assertTrue(InvitationRules::mayInvite($platform, $this->tenants['B']['employer'], Role::EmployerAdmin));
        $this->assertTrue(InvitationRules::mayInvite($platform, $this->tenants['B']['employer'], Role::Employee));
        $this->assertTrue(InvitationRules::mayInvite($platform, $this->shopWithoutLogin(), Role::Merchant));
    }

    public function test_hr_admins_merchants_and_employees_cant_invite_for_a_merchant_or_district(): void
    {
        $shop = $this->shopWithoutLogin();
        foreach ([Role::EmployerAdmin, Role::Merchant, Role::Employee] as $role) {
            $user = $this->tenantUser('A', $role);
            $this->assertFalse(InvitationRules::mayInvite($user, $shop, Role::Merchant), $role->value);
            $this->assertFalse(InvitationRules::mayInvite($user, $this->tenants['A']['district'], Role::BidAdmin), $role->value);
        }
    }

    public function test_judges_never_invite(): void
    {
        $judge = User::factory()->role(Role::Judge)->create();
        $this->assertFalse(InvitationRules::mayInvite($judge, $this->shopWithoutLogin(), Role::Merchant));
        $this->assertFalse(InvitationRules::mayInvite($judge, $this->tenants['A']['employer'], Role::EmployerAdmin));
        $this->assertFalse(InvitationRules::mayInvite($judge, $this->tenants['A']['district'], Role::BidAdmin));
    }

    public function test_the_shared_demo_bid_login_cant_invite_on_the_live_site(): void
    {
        $a = $this->tenantUser('A', Role::BidAdmin);
        config(['demo.accounts.bid_admin.email' => $a->email]);
        $this->assertTrue(DemoLogins::isSharedLogin($a));

        $this->assertSame(InvitationRules::INVITES_LOCKED, InvitationRules::refusal($a, $this->shopWithoutLogin(), Role::Merchant));
        $this->assertSame(InvitationRules::INVITES_LOCKED, InvitationRules::refusal($a, $this->tenants['A']['employer'], Role::EmployerAdmin));
        // Inside a sandbox it may: SandboxBidInvitationTest.
    }

    public function test_a_merchant_that_is_not_approved_and_live_gets_no_invite(): void
    {
        $a = $this->tenantUser('A', Role::BidAdmin);
        $shop = $this->shopWithoutLogin();
        Merchant::whereKey($shop->id)->update(['live_at' => null]);

        $this->assertSame(InvitationRules::MERCHANT_NOT_LIVE, InvitationRules::refusal($a, $shop->fresh(), Role::Merchant));
    }

    public function test_a_shop_gets_one_open_invite_and_none_while_its_login_has_access(): void
    {
        $a = $this->tenantUser('A', Role::BidAdmin);
        $shop = $this->shopWithoutLogin();
        app(Invitations::class)->create($a, $shop, Role::Merchant, 'owner@example.test');

        try {
            app(Invitations::class)->create($a, $shop, Role::Merchant, 'someone.else@example.test');
            $this->fail('a second open invite for one shop');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(Invitations::ALREADY_PENDING_SHOP, $e->getMessage());
        }

        $linked = $this->tenants['A']['merchant'];   // Farragut Grind: its login has access
        try {
            app(Invitations::class)->create($a, $linked, Role::Merchant, 'new.owner@example.test');
            $this->fail('an invite for a shop whose login has access');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(Invitations::SHOP_HAS_LOGIN, $e->getMessage());
        }
    }

    public function test_a_bid_admin_revokes_and_renews_its_district_invites_but_not_another_districts(): void
    {
        $platform = $this->signIn(Role::PlatformAdmin);
        $b = app(Invitations::class)->create($platform, $this->tenants['B']['employer'], Role::EmployerAdmin, 'b.hr@example.test')['invitation'];
        $a = $this->tenantUser('A', Role::BidAdmin);
        $mine = app(Invitations::class)->create($a, $this->shopWithoutLogin(), Role::Merchant, 'shop@example.test')['invitation'];

        $renewed = app(Invitations::class)->newLink($mine, $a);
        $this->assertNotNull($mine->fresh()->revoked_at);
        app(Invitations::class)->revoke($renewed['invitation'], $a);
        $this->assertNotNull($renewed['invitation']->fresh()->revoked_at);

        $this->expectException(InvalidArgumentException::class);
        app(Invitations::class)->revoke($b, $a);
    }
}
