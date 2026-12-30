<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations\InvitationNotValid;
use App\Services\Invitations\Invitations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesInvitations;
use Tests\TestCase;

/**
 * Using an invite link (ADR 0047 §4, step 6): a new account, an existing
 * account, signed in as someone else, and every kind of miss showing the
 * same plain page.
 */
class InvitationAcceptTest extends TestCase
{
    use MakesInvitations, RefreshDatabase;

    private const PASSWORD = 'a-long-fake-password-for-tests';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_a_new_person_makes_an_account_and_lands_on_their_wallet(): void
    {
        $hr = $this->hrAdmin();
        $row = $this->rosterRow();
        $made = $this->makeInvite($hr, Role::Employee, 'Wren.New@Example.test', $row);
        auth()->logout();

        $this->openInvite($made['key'])->assertRedirect(route('invite.show'));
        $this->get(route('invite.show'))->assertOk()->assertSee('wren.new@example.test')->assertSee('Create my account');

        $this->post(route('invite.accept'), [
            'name' => 'Wren Okafor', 'email' => 'WREN.new@example.test',
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ])->assertRedirect(route('employee.wallet'));

        $user = User::where('email', 'wren.new@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame($user->id, $row->fresh()->user_id, 'The roster row is linked');
        $m = OrganizationMembership::where('user_id', $user->id)->sole();
        $this->assertSame(Role::Employee, $m->role);
        $this->assertSame($row->employer_id, $m->organization_id);
        $this->assertSame($hr->id, $m->created_by_user_id);
        $this->assertSame($made['invitation']->id, $m->invitation_id);

        $invitation = $made['invitation']->fresh();
        $this->assertNotNull($invitation->accepted_at);
        $this->assertSame($user->id, $invitation->accepted_by_user_id);
        $this->assertNull($invitation->token_hash, 'The hash is cleared once used');

        $this->followingRedirects()->get(route('dashboard'))->assertOk()->assertSee('My Wallet');
        $this->get(route('employee.wallet'))->assertOk();
    }

    public function test_the_typed_email_must_be_the_invite_email(): void
    {
        $made = $this->makeInvite($this->hrAdmin());
        auth()->logout();
        $this->openInvite($made['key']);

        $this->post(route('invite.accept'), ['name' => 'Wren Okafor', 'email' => 'someone.else@example.test',
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertSessionHasErrors(['email' => 'Type the email address this invite was sent to.']);
        $this->assertGuest();
        $this->assertFalse(User::where('email', 'wren.new@example.test')->exists());
        $this->assertTrue($made['invitation']->fresh()->isOpen());
    }

    public function test_an_existing_account_signs_in_then_accepts_and_gets_the_membership(): void
    {
        $hr = $this->hrAdmin();
        $existing = User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create(['email' => 'pat.existing@example.test', 'password' => self::PASSWORD]);
        $made = $this->makeInvite($hr, Role::EmployerAdmin, 'pat.existing@example.test');
        auth()->logout();

        $this->openInvite($made['key']);
        $this->get(route('invite.show'))->assertOk()->assertSee('Sign in to accept')->assertDontSee('Create my account');
        $this->post(route('login'), ['email' => 'pat.existing@example.test', 'password' => self::PASSWORD])
            ->assertRedirect(route('invite.show'));
        $this->get(route('invite.show'))->assertOk()->assertSee('Accept the invite');
        $this->post(route('invite.accept'))->assertRedirect(route('employer.dashboard'));

        $m = OrganizationMembership::where('user_id', $existing->id)->sole();
        $this->assertSame(Role::EmployerAdmin, $m->role);
        $this->assertSame($made['invitation']->id, $m->invitation_id);
    }

    public function test_signed_in_as_someone_else_says_who_the_invite_is_for_and_offers_log_out(): void
    {
        $hr = $this->hrAdmin();
        $made = $this->makeInvite($hr, Role::EmployerAdmin, 'other.person@example.test');

        $this->openInvite($made['key']);
        $this->get(route('invite.show'))->assertOk()
            ->assertSee('other.person@example.test')->assertSee($hr->email)->assertSee('Log out');
        $this->post(route('invite.accept'))->assertRedirect(route('invite.show'));
        $this->assertTrue($made['invitation']->fresh()->isOpen(), 'Nothing used');
        $this->assertSame(0, OrganizationMembership::where('invitation_id', $made['invitation']->id)->count());
    }

    public function test_every_kind_of_miss_gets_the_same_page(): void
    {
        $hr = $this->hrAdmin();
        $used = $this->makeInvite($hr, Role::EmployerAdmin, 'used@example.test');
        $revoked = $this->makeInvite($hr, Role::EmployerAdmin, 'revoked@example.test');
        $expired = $this->makeInvite($hr, Role::EmployerAdmin, 'expired@example.test');
        app(Invitations::class)->revoke($revoked['invitation'], $hr);
        Invitation::whereKey($expired['invitation']->id)->update(['expires_at' => now()->subSecond()]);
        $usedUser = User::factory()->withoutMembership()->create(['email' => 'used@example.test']);
        app(Invitations::class)->accept($used['invitation'], $usedUser);
        auth()->logout();

        $wrong = $used['invitation']->id.'.'.str_repeat('A', 48);
        $bodies = [];
        foreach (['used' => $used['key'], 'revoked' => $revoked['key'], 'expired' => $expired['key'], 'wrong token' => $wrong, 'unknown id' => '999999.'.str_repeat('b', 48), 'junk' => 'not-a-link'] as $what => $key) {
            $response = $this->openInvite($key);
            $response->assertStatus(404)->assertSee(InvitationNotValid::MESSAGE);
            $bodies[$what] = preg_replace('/name="_token" value="[^"]*"|<meta name="csrf-token" content="[^"]*"| nonce="[^"]*"/', '', $response->getContent());
        }
        $this->assertCount(1, array_unique($bodies), 'Every miss is the same page');

        $this->get(route('invite.show'))->assertStatus(404)->assertSee(InvitationNotValid::MESSAGE);
        $this->post(route('invite.accept'))->assertStatus(404);
    }

    public function test_a_link_is_used_once_even_when_two_sessions_opened_it(): void
    {
        $made = $this->makeInvite($this->hrAdmin(), Role::EmployerAdmin, 'twice@example.test');
        auth()->logout();
        $this->openInvite($made['key']);
        $session = session()->all();

        $data = ['name' => 'Twice Person', 'email' => 'twice@example.test', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
        $this->post(route('invite.accept'), $data)->assertRedirect(route('employer.dashboard'));
        auth()->logout();
        $this->withSession($session)->post(route('invite.accept'), $data)->assertStatus(404);

        $this->assertSame(1, User::where('email', 'twice@example.test')->count());
        $this->assertSame(1, OrganizationMembership::where('invitation_id', $made['invitation']->id)->count());
    }

    public function test_the_service_refuses_a_second_accept_with_not_valid(): void
    {
        $made = $this->makeInvite($this->hrAdmin(), Role::EmployerAdmin, 'race@example.test');
        $a = User::factory()->withoutMembership()->create(['email' => 'race@example.test']);
        app(Invitations::class)->accept($made['invitation'], $a);

        $this->expectException(InvitationNotValid::class);
        app(Invitations::class)->accept(Invitation::find($made['invitation']->id), $a);
    }

    public function test_a_judge_or_removed_account_with_the_email_gets_the_not_valid_page(): void
    {
        $made = $this->makeInvite($this->hrAdmin(), Role::EmployerAdmin, 'gone@example.test');
        User::factory()->withoutMembership()->create(['email' => 'gone@example.test', 'revoked_at' => now()]);
        auth()->logout();
        $this->openInvite($made['key']);
        $this->get(route('invite.show'))->assertStatus(404);
    }

    public function test_an_employee_invite_whose_roster_row_was_taken_meanwhile_is_not_used(): void
    {
        $hr = $this->hrAdmin();
        $row = $this->rosterRow();
        $made = $this->makeInvite($hr, Role::Employee, 'late@example.test', $row);
        $someone = User::factory()->withoutMembership()->create();
        $row->forceFill(['user_id' => $someone->id])->save();
        auth()->logout();

        $this->openInvite($made['key']);
        $this->post(route('invite.accept'), ['name' => 'Late Person', 'email' => 'late@example.test',
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])->assertRedirect(route('invite.show'));
        // Only the login that wallet belongs to could use it now (ADR 0061).
        $this->get(route('invite.show'))->assertOk()->assertSee('You already have a wallet here');
        $this->assertFalse(User::where('email', 'late@example.test')->exists(), 'No account is made');
        $this->assertSame($someone->id, $row->fresh()->user_id);
        $this->assertTrue($made['invitation']->fresh()->isOpen());
    }

    public function test_an_account_with_another_wallet_cant_take_an_employee_invite(): void
    {
        $hr = $this->hrAdmin();
        $made = $this->makeInvite($hr, Role::Employee, 'walleted@example.test');
        $other = $this->rosterRow(null, 'Another Row');   // any other roster row: one wallet per login
        $user = User::factory()->role(Role::Employee)->withoutMembership()->create(['email' => 'walleted@example.test']);
        $other->forceFill(['user_id' => $user->id])->save();
        $this->actingAsWithoutMembership($user);

        $this->openInvite($made['key']);
        $this->post(route('invite.accept'))->assertRedirect(route('invite.show'));
        $this->get(route('invite.show'))->assertSee(Invitations::ALREADY_HAS_WALLET);
        $this->assertTrue($made['invitation']->fresh()->isOpen());
    }
}
