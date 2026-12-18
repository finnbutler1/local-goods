<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Invitation;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations\Invitations;
use App\Services\Memberships\RevokeMembership;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\MakesInvitations;
use Tests\TestCase;

/**
 * A merchant login invite (ADR 0047 step 7): accepting it makes the login
 * the shop's one login (merchants.user_id, as going live does) with its
 * merchant membership. One login per shop: a shop whose login still has
 * access is refused, a removed login's link is replaced, and a login that
 * runs another shop can't take a second.
 */
class MerchantInvitationTest extends TestCase
{
    use MakesInvitations, RefreshDatabase;

    private const PASSWORD = 'a-long-fake-password-for-tests';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function shop(): Merchant
    {
        return Merchant::approvedAndLive()->whereNull('user_id')->where('is_demo', true)->orderBy('id')->firstOrFail();
    }

    /** @return array{key: string, invitation: Invitation} */
    private function inviteFor(Merchant $shop, string $email): array
    {
        $made = app(Invitations::class)->create($this->signIn(Role::BidAdmin), $shop, Role::Merchant, $email);
        $made['key'] = substr($made['link'], strpos($made['link'], '#') + 1);
        auth()->logout();

        return $made;
    }

    private function acceptAsNew(string $key, string $email): void
    {
        $this->openInvite($key)->assertRedirect(route('invite.show'));
        $this->get(route('invite.show'))->assertOk()->assertSee('the merchant login');
        $this->post(route('invite.accept'), ['name' => 'Ola Shopkeeper', 'email' => $email,
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('merchant.dashboard'));
    }

    public function test_accepting_links_the_new_login_to_that_shop_and_lands_on_the_merchant_page(): void
    {
        $shop = $this->shop();
        $made = $this->inviteFor($shop, 'ola.shop@example.test');
        $this->acceptAsNew($made['key'], 'ola.shop@example.test');

        $user = User::where('email', 'ola.shop@example.test')->firstOrFail();
        $this->assertSame(Role::Merchant, $user->accountType());
        $this->assertSame($user->id, $shop->fresh()->user_id);
        $m = OrganizationMembership::where('user_id', $user->id)->sole();
        $this->assertSame([OrganizationMembership::TYPE_MERCHANT, $shop->id, Role::Merchant], [$m->organization_type, $m->organization_id, $m->role]);
        $this->assertSame($made['invitation']->id, $m->invitation_id);

        $this->get(route('merchant.dashboard'))->assertOk()->assertSee($shop->name);
        $this->assertSame(1, Merchant::where('user_id', $user->id)->count(), 'One shop, the invited one');
    }

    public function test_a_shop_that_gets_a_login_before_the_invite_is_used_refuses_it(): void
    {
        $shop = $this->shop();
        $made = $this->inviteFor($shop, 'late@example.test');
        $other = User::factory()->role(Role::Merchant)->create();
        Merchant::whereKey($shop->id)->update(['user_id' => $other->id]);
        OrganizationMembership::ensure($other, Role::Merchant, $shop);

        $this->openInvite($made['key']);
        $this->post(route('invite.accept'), ['name' => 'Late Person', 'email' => 'late@example.test',
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('invite.show'))->assertSessionHas('error', Invitations::SHOP_HAS_LOGIN);

        $this->assertSame($other->id, $shop->fresh()->user_id);
        $this->assertTrue($made['invitation']->fresh()->isOpen(), 'Nothing changed: the invite is still open');
        $this->assertFalse(User::where('email', 'late@example.test')->exists());
    }

    public function test_after_a_login_is_removed_the_shop_can_be_given_to_a_new_login(): void
    {
        $shop = $this->shop();
        $first = $this->inviteFor($shop, 'first.owner@example.test');
        $this->acceptAsNew($first['key'], 'first.owner@example.test');
        $old = User::where('email', 'first.owner@example.test')->firstOrFail();
        auth()->logout();

        $membership = OrganizationMembership::where('user_id', $old->id)->sole();
        app(RevokeMembership::class)->revoke($membership, $this->signIn(Role::BidAdmin), 'Sold the shop');
        auth()->logout();

        $second = $this->inviteFor($shop, 'second.owner@example.test');
        $this->acceptAsNew($second['key'], 'second.owner@example.test');
        $new = User::where('email', 'second.owner@example.test')->firstOrFail();

        $this->assertSame($new->id, $shop->fresh()->user_id, 'The link moved to the new login');
        $this->assertFalse($membership->fresh()->isActive(), 'The old login keeps its removed membership');
        $this->assertSame('Sold the shop', $membership->fresh()->revoke_reason);
    }

    public function test_a_login_that_already_runs_a_shop_cant_take_a_second(): void
    {
        $owner = User::factory()->role(Role::Merchant)->create(['email' => 'two.shops@example.test']);
        $first = $this->shop();
        Merchant::whereKey($first->id)->update(['user_id' => $owner->id]);
        OrganizationMembership::ensure($owner, Role::Merchant, $first);
        $second = Merchant::approvedAndLive()->whereNull('user_id')->where('is_demo', true)->whereKeyNot($first->id)->orderBy('id')->firstOrFail();

        $made = app(Invitations::class)->create($this->signIn(Role::BidAdmin), $second, Role::Merchant, 'two.shops@example.test');

        try {
            app(Invitations::class)->accept($made['invitation'], $owner);
            $this->fail('a second shop for one login');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(Invitations::ALREADY_RUNS_A_SHOP, $e->getMessage());
        }
        $this->assertNull($second->fresh()->user_id);
        $this->assertTrue($made['invitation']->fresh()->isOpen());
    }
}
