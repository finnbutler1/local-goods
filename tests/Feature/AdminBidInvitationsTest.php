<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Invitation;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations\Invitations;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\TwoTenants;
use Tests\TestCase;

/**
 * The platform admin's Invitations page (ADR 0047 step 7): BID admin invites
 * to any district and merchant login invites, every pending invite with its
 * organization, and accepting a BID admin invite lands on the BID admin's Home.
 */
class AdminBidInvitationsTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SeedsOnAFixedDate, TwoTenants;

    private const PASSWORD = 'a-long-fake-password-for-tests';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();
    }

    public function test_the_platform_admin_invites_a_bid_admin_who_lands_on_that_districts_home(): void
    {
        $this->signIn(Role::PlatformAdmin);
        $district = $this->tenants['B']['district'];
        $this->get(route('admin.invitations'))->assertOk()->assertSee('Invite a BID admin')->assertSee($district->name);

        $link = $this->post(route('admin.invitations.store'), ['kind' => 'bid_admin', 'district_id' => $district->id, 'email' => 'second.bid@example.test'])
            ->assertRedirect(route('admin.invitations').'#new-invite-link')->getSession()->get('new_invitation_link')['url'];
        $invite = Invitation::where('email', 'second.bid@example.test')->sole();
        $this->assertSame([OrganizationMembership::TYPE_DISTRICT, $district->id, Role::BidAdmin], [$invite->organization_type, $invite->organization_id, $invite->role]);
        $this->get(route('admin.invitations'))->assertSee('second.bid@example.test')->assertSee('BID admin');

        auth()->logout();
        $this->post(route('invite.open'), ['link' => substr($link, strpos($link, '#') + 1)])->assertRedirect(route('invite.show'));
        $this->get(route('invite.show'))->assertOk()->assertSee('a BID admin');
        $this->post(route('invite.accept'), ['name' => 'Bea Second', 'email' => 'second.bid@example.test',
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])->assertRedirect(route('bid-admin.home'));

        $user = User::where('email', 'second.bid@example.test')->sole();
        $this->assertSame($district->id, OrganizationMembership::where('user_id', $user->id)->sole()->organization_id);
        $this->get(route('bid-admin.people'))->assertRedirect(route('account.two-step'));   // set up two-step first (ADR 0056)
        $this->actingAs($user);
        $this->get(route('bid-admin.people'))->assertOk()->assertSee($this->tenants['B']['employer']->name)->assertDontSee('Meridian');
    }

    public function test_the_platform_admin_invites_a_merchant_login_and_sees_every_pending_invite(): void
    {
        $this->signIn(Role::PlatformAdmin);
        $shop = Merchant::approvedAndLive()->whereNull('user_id')->orderBy('id')->firstOrFail();
        $this->post(route('admin.invitations.store'), ['kind' => 'merchant', 'merchant_id' => $shop->id, 'email' => 'shop.owner@example.test'])
            ->assertSessionHas('new_invitation_link');
        app(Invitations::class)->create($this->tenantUser('A', Role::BidAdmin), $this->tenants['A']['employer'], Role::EmployerAdmin, 'from.bid@example.test');

        $this->signIn(Role::PlatformAdmin);
        $this->get(route('admin.invitations'))->assertOk()
            ->assertSee('shop.owner@example.test')->assertSee($shop->name)->assertSee('Merchant login')
            ->assertSee('from.bid@example.test')->assertSee($this->tenants['A']['employer']->name);

        $invite = Invitation::where('email', 'shop.owner@example.test')->sole();
        $this->post(route('admin.invitations.revoke', $invite), ['confirmed' => Confirmations::REVOKE_INVITATION])->assertRedirect();
        $this->assertNotNull($invite->fresh()->revoked_at);
    }

    public function test_a_missing_district_or_merchant_says_so(): void
    {
        $this->signIn(Role::PlatformAdmin);
        $this->post(route('admin.invitations.store'), ['kind' => 'bid_admin', 'district_id' => 999999, 'email' => 'x@example.test'])
            ->assertSessionHasErrorsIn('invite-bid', ['district_id' => 'Choose a district.']);
        $this->post(route('admin.invitations.store'), ['kind' => 'merchant', 'merchant_id' => 999999, 'email' => 'x@example.test'])
            ->assertSessionHasErrorsIn('invite-shop', ['merchant_id' => 'Choose a merchant.']);
        $this->assertSame(0, Invitation::count());
    }
}
