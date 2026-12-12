<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Invitation;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations\InvitationRules;
use App\Services\Invitations\Invitations;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\TwoTenants;
use Tests\TestCase;

/**
 * The BID People page (ADR 0047 step 7): a BID admin invites an employer's
 * HR admin or a merchant's login in its own district, revokes and renews
 * those invites, and removes access there. Another district's employer,
 * merchant, invite or membership answers 404 and nothing changes.
 */
class BidPeoplePageTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SeedsOnAFixedDate, TwoTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();
    }

    private function shop(): Merchant
    {
        return Merchant::inDistrict($this->tenants['A']['district'])->approvedAndLive()->whereNull('user_id')->orderBy('id')->firstOrFail();
    }

    public function test_the_page_lists_the_districts_employers_shops_and_people_only(): void
    {
        $this->actingAs($this->tenantUser('A', Role::BidAdmin));
        $page = $this->get(route('bid-admin.people'))->assertOk()
            ->assertSee('District People')->assertSee($this->tenants['A']['employer']->name)->assertSee($this->shop()->name)
            ->assertSee('Make invite link')->getContent();

        $this->assertStringNotContainsStringIgnoringCase(self::MARKER_B, $page);
        $this->assertStringNotContainsString('>'.$this->tenants['A']['merchant']->name.'</option>', $page, 'A shop whose login has access is not offered');
        $this->assertStringNotContainsString($this->tenantUser('A', Role::EmployerAdmin)->name, $page, 'People by initials only');
    }

    public function test_a_bid_admin_makes_an_hr_admin_invite_and_a_merchant_invite(): void
    {
        $this->actingAs($this->tenantUser('A', Role::BidAdmin));

        $this->post(route('bid-admin.invitations.store'), ['kind' => 'employer_admin', 'employer_id' => $this->tenants['A']['employer']->id, 'email' => 'New.HR@example.test'])
            ->assertRedirect(route('bid-admin.people').'#new-invite-link')->assertSessionHas('new_invitation_link');
        $this->post(route('bid-admin.invitations.store'), ['kind' => 'merchant', 'merchant_id' => $this->shop()->id, 'email' => 'owner@example.test'])
            ->assertSessionHas('new_invitation_link');

        $this->assertSame(Role::EmployerAdmin, Invitation::where('email', 'new.hr@example.test')->sole()->role);
        $this->assertSame(OrganizationMembership::TYPE_MERCHANT, Invitation::where('email', 'owner@example.test')->sole()->organization_type);
        $this->get(route('bid-admin.people'))->assertSee('new.hr@example.test')->assertSee('owner@example.test')->assertSee('Merchant login');
    }

    public function test_another_districts_employer_merchant_invite_or_membership_is_a_404(): void
    {
        $platform = $this->signIn(Role::PlatformAdmin);
        $invite = app(Invitations::class)->create($platform, $this->tenants['B']['employer'], Role::EmployerAdmin, 'b.hr@example.test')['invitation'];
        $membership = OrganizationMembership::where('user_id', $this->tenantUser('B', Role::Merchant)->id)->sole();

        $this->actingAs($this->tenantUser('A', Role::BidAdmin));
        $this->post(route('bid-admin.invitations.store'), ['kind' => 'employer_admin', 'employer_id' => $this->tenants['B']['employer']->id, 'email' => 'x@example.test'])->assertNotFound();
        $this->post(route('bid-admin.invitations.store'), ['kind' => 'merchant', 'merchant_id' => $this->tenants['B']['merchant']->id, 'email' => 'y@example.test'])->assertNotFound();
        $this->post(route('bid-admin.invitations.revoke', $invite), ['confirmed' => Confirmations::REVOKE_INVITATION])->assertNotFound();
        $this->post(route('bid-admin.invitations.renew', $invite), ['confirmed' => Confirmations::NEW_INVITATION_LINK])->assertNotFound();
        $this->get(route('bid-admin.memberships.edit', $membership))->assertNotFound();
        $this->post(route('bid-admin.memberships.revoke', $membership), ['reason' => 'Not ours', 'confirmed' => Confirmations::REMOVE_MEMBERSHIP])->assertNotFound();

        $this->assertTrue($invite->fresh()->isOpen());
        $this->assertTrue($membership->fresh()->isActive());
        $this->assertSame(1, Invitation::count());
    }

    public function test_employee_invites_and_memberships_are_not_the_bids(): void
    {
        $hrInvite = app(Invitations::class)->create($this->tenantUser('A', Role::EmployerAdmin), $this->tenants['A']['employer'], Role::EmployerAdmin, 'a.hr2@example.test')['invitation'];
        $employee = OrganizationMembership::where('user_id', $this->tenantUser('A', Role::Employee)->id)->sole();

        $this->actingAs($this->tenantUser('A', Role::BidAdmin));
        $this->get(route('bid-admin.memberships.edit', $employee))->assertNotFound();
        $this->get(route('bid-admin.people'))->assertSee('a.hr2@example.test');
        $this->post(route('bid-admin.invitations.revoke', $hrInvite), ['confirmed' => Confirmations::REVOKE_INVITATION])
            ->assertRedirect(route('bid-admin.people').'#pending-invites');
        $this->assertNotNull($hrInvite->fresh()->revoked_at, 'A BID admin may revoke an HR admin invite in its district');
    }

    public function test_a_bid_admin_removes_a_merchant_login_with_a_reason_and_confirmation(): void
    {
        $membership = OrganizationMembership::where('user_id', $this->tenantUser('A', Role::Merchant)->id)->sole();
        $this->actingAs($this->tenantUser('A', Role::BidAdmin));

        $this->get(route('bid-admin.memberships.edit', $membership))->assertOk()->assertSee('Remove Access');
        $this->post(route('bid-admin.memberships.revoke', $membership), ['reason' => 'Shop closed'])->assertOk()->assertSee('Remove access');
        $this->assertTrue($membership->fresh()->isActive(), 'Nothing changes before the confirmation');

        $this->post(route('bid-admin.memberships.revoke', $membership), ['reason' => 'Shop closed', 'confirmed' => Confirmations::REMOVE_MEMBERSHIP])
            ->assertRedirect(route('bid-admin.people').'#with-access');
        $this->assertSame('Shop closed', $membership->fresh()->revoke_reason);
    }

    public function test_judges_look_read_only_and_the_shared_demo_login_cant_invite(): void
    {
        $this->actingAs(User::factory()->role(Role::Judge)->create());
        $this->get(route('bid-admin.people'))->assertOk()->assertSee('Read-only view')->assertDontSee('Make invite link');

        $a = $this->tenantUser('A', Role::BidAdmin);
        config(['demo.accounts.bid_admin.email' => $a->email]);
        $this->actingAs($a);
        $this->get(route('bid-admin.people'))->assertOk()->assertSee(InvitationRules::INVITES_LOCKED)->assertDontSee('Make invite link');
        $this->post(route('bid-admin.invitations.store'), ['kind' => 'merchant', 'merchant_id' => $this->shop()->id, 'email' => 'owner@example.test'])
            ->assertSessionHasErrorsIn('invite', ['form' => InvitationRules::INVITES_LOCKED]);
        $this->assertSame(0, Invitation::count());
    }
}
