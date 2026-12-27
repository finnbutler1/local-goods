<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employer;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations\InvitationRules;
use App\Services\Invitations\Invitations;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\MakesInvitations;
use Tests\TestCase;

/**
 * Who may invite whom, and making, listing, revoking and renewing invite
 * links (ADR 0047 §4, step 6).
 */
class InvitationRulesTest extends TestCase
{
    use DuringJudging, MakesInvitations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function otherEmployer(): Employer
    {
        $first = $this->firstEmployer();

        $copy = $first->replicate();
        $copy->name = 'Second Employer Co';
        $copy->save();

        return $copy;
    }

    public function test_each_role_may_or_may_not_invite(): void
    {
        $employer = $this->firstEmployer();
        // [employee invite, HR admin invite]: since step 7 the district's BID admin invites HR admins, never employees.
        $expect = ['employer_admin' => [true, true], 'platform_admin' => [true, true], 'bid_admin' => [false, true], 'merchant' => [false, false], 'employee' => [false, false]];
        foreach ($expect as $value => [$employee, $admin]) {
            $user = $this->signIn(Role::from($value));
            $this->assertSame($employee, InvitationRules::mayInvite($user, $employer, Role::Employee), $value);
            $this->assertSame($admin, InvitationRules::mayInvite($user, $employer, Role::EmployerAdmin), $value);
            $this->assertFalse(InvitationRules::mayInvite($user, $employer, Role::BidAdmin), "{$value}: a BID admin invite is to a district, not an employer");
        }

        $judge = User::factory()->role(Role::Judge)->create();
        $this->assertFalse(InvitationRules::mayInvite($judge, $employer, Role::Employee));
    }

    public function test_an_hr_admin_invites_only_to_their_own_employer(): void
    {
        $hr = $this->hrAdmin();
        $other = $this->otherEmployer();
        $this->assertFalse(InvitationRules::mayInvite($hr, $other, Role::Employee));

        $this->expectException(InvalidArgumentException::class);
        app(Invitations::class)->create($hr, $other, Role::EmployerAdmin, 'x@example.test');
    }

    public function test_the_platform_admin_invites_to_any_employer(): void
    {
        $admin = $this->signIn(Role::PlatformAdmin);
        $other = $this->otherEmployer();
        $made = app(Invitations::class)->create($admin, $other, Role::EmployerAdmin, 'Boss@Example.test');
        $this->assertSame('boss@example.test', $made['invitation']->email);
        $this->assertSame($other->id, $made['invitation']->organization_id);

        $this->get(route('admin.invitations'))->assertOk()->assertSee('boss@example.test')->assertSee('Second Employer Co');
        $this->post(route('admin.invitations.revoke', $made['invitation']), ['confirmed' => Confirmations::REVOKE_INVITATION])
            ->assertRedirect();
        $this->assertNotNull($made['invitation']->fresh()->revoked_at);
    }

    public function test_another_employers_invite_roster_row_and_membership_are_404_for_an_hr_admin(): void
    {
        $hr = $this->hrAdmin();
        $other = $this->otherEmployer();
        $admin = User::factory()->role(Role::PlatformAdmin)->create();
        $foreign = app(Invitations::class)->create($admin, $other, Role::EmployerAdmin, 'theirs@example.test')['invitation'];
        $row = $this->rosterRow($other, 'Foreign Row');
        $theirHr = User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create();
        $m = OrganizationMembership::ensure($theirHr, Role::EmployerAdmin, $other);

        $this->actingAs($hr);
        $this->post(route('employer.invitations.revoke', $foreign), ['confirmed' => Confirmations::REVOKE_INVITATION])->assertNotFound();
        $this->post(route('employer.invitations.renew', $foreign), ['confirmed' => Confirmations::NEW_INVITATION_LINK])->assertNotFound();
        $this->post(route('employer.roster.update', $row), ['display_name' => 'Changed'])->assertNotFound();
        $this->post(route('employer.roster.destroy', $row), ['confirmed' => Confirmations::REMOVE_ROSTER_ROW])->assertNotFound();
        $this->get(route('employer.memberships.edit', $m))->assertNotFound();
        $this->post(route('employer.memberships.revoke', $m), ['reason' => 'Left the company', 'confirmed' => Confirmations::REMOVE_MEMBERSHIP])->assertNotFound();
        $this->assertTrue($foreign->fresh()->isOpen());
        $this->assertTrue($m->fresh()->isActive());
    }

    public function test_a_shared_demo_login_cant_invite_on_the_live_site(): void
    {
        $hr = $this->hrAdmin();
        config(['demo.accounts.employer_admin.email' => $hr->email]);

        $this->get(route('employer.people'))->assertOk()->assertSee(InvitationRules::INVITES_LOCKED)->assertDontSee('Make invite link');
        $this->post(route('employer.invitations.store'), ['role' => 'employer_admin', 'email' => 'new.hr@example.test'])
            ->assertSessionHasErrorsIn('invite', ['form' => InvitationRules::INVITES_LOCKED]);
        $this->assertSame(0, Invitation::count());
    }

    public function test_the_hr_admin_makes_an_invite_and_sees_the_link_once(): void
    {
        $this->hrAdmin();
        $row = $this->rosterRow();
        Log::spy();

        $response = $this->post(route('employer.invitations.store'), ['role' => 'employee', 'email' => 'wren@example.test', 'employee_id' => $row->id]);
        $response->assertRedirect(route('employer.people').'#new-invite-link');
        $link = session('new_invitation_link')['url'];
        $this->assertMatchesRegularExpression('#^'.preg_quote(route('invite'), '#').'\#\d+\.[A-Za-z0-9]{48}$#', $link);
        $this->assertStringNotContainsString(substr($link, strpos($link, '#')), (string) $response->headers->get('Location'), 'Never in a URL');

        $page = $this->get(route('employer.people'))->assertOk()
            ->assertSee($link, false)->assertSee('Send this link yourself. It works once, for this email, until')
            ->assertSee('wren@example.test');
        $this->assertStringContainsString('print-hide', $page->getContent());
        $this->get(route('employer.people'))->assertOk()->assertDontSee($link, false)->assertSee('wren@example.test');

        $token = substr($link, strrpos($link, '.') + 1);
        foreach (Invitation::all() as $invitation) {
            foreach ($invitation->getAttributes() as $value) {
                $this->assertStringNotContainsString($token, (string) $value, 'The token is never stored');
            }
        }
        $this->assertSame(hash('sha256', $token), Invitation::sole()->token_hash);
        Log::shouldNotHaveReceived('info');
    }

    public function test_one_open_invite_per_roster_row_and_per_email(): void
    {
        $hr = $this->hrAdmin();
        $row = $this->rosterRow();
        $this->makeInvite($hr, Role::Employee, 'first@example.test', $row);

        $this->post(route('employer.invitations.store'), ['role' => 'employee', 'email' => 'second@example.test', 'employee_id' => $row->id])
            ->assertSessionHasErrorsIn('invite', ['employee_id' => Invitations::ALREADY_PENDING_PERSON]);
        $this->post(route('employer.invitations.store'), ['role' => 'employee', 'email' => 'first@example.test', 'employee_id' => $this->rosterRow()->id])
            ->assertSessionHasErrorsIn('invite', ['email' => Invitations::ALREADY_PENDING_EMAIL]);
        $this->post(route('employer.invitations.store'), ['role' => 'employee', 'email' => 'nobody@example.test'])
            ->assertSessionHasErrorsIn('invite', ['employee_id' => Invitations::PICK_ROSTER_ROW]);
        $this->assertSame(1, Invitation::count());
    }

    public function test_at_most_two_hundred_open_invites_per_employer(): void
    {
        $hr = $this->hrAdmin();
        $employer = $this->firstEmployer();
        $rows = collect(range(1, 200))->map(fn ($i) => [
            'token_hash' => hash('sha256', "fake-{$i}"), 'organization_type' => 'employer', 'organization_id' => $employer->id,
            'role' => 'employer_admin', 'email' => "cap{$i}@example.test", 'invited_by_user_id' => $hr->id,
            'expires_at' => now()->addDays(7), 'created_at' => now(), 'updated_at' => now(),
        ]);
        Invitation::insert($rows->all());

        $this->post(route('employer.invitations.store'), ['role' => 'employer_admin', 'email' => 'one.more@example.test'])
            ->assertSessionHasErrorsIn('invite', ['form' => sprintf(Invitations::TOO_MANY, 200)]);

        Invitation::whereKey(Invitation::min('id'))->update(['expires_at' => now()->subMinute()]);
        $this->post(route('employer.invitations.store'), ['role' => 'employer_admin', 'email' => 'one.more@example.test'])
            ->assertSessionHasNoErrors();
    }

    public function test_making_invites_is_throttled_per_user(): void
    {
        $this->assertContains('throttle:30,60,employer.invitations.store', Route::getRoutes()->getByName('employer.invitations.store')->gatherMiddleware());
        $this->assertContains('throttle:30,60,admin.invitations.store', Route::getRoutes()->getByName('admin.invitations.store')->gatherMiddleware());
        $this->assertContains('throttle:10,1,invite.accept', Route::getRoutes()->getByName('invite.accept')->gatherMiddleware());
        $this->assertContains('throttle:10,1,invite.open', Route::getRoutes()->getByName('invite.open')->gatherMiddleware());
    }

    public function test_revoke_and_new_link(): void
    {
        $hr = $this->hrAdmin();
        $made = $this->makeInvite($hr, Role::EmployerAdmin, 'swap@example.test');

        $this->post(route('employer.invitations.renew', $made['invitation']))->assertOk()->assertSee('Make a new link');
        $this->post(route('employer.invitations.renew', $made['invitation']), ['confirmed' => Confirmations::NEW_INVITATION_LINK])
            ->assertRedirect(route('employer.people').'#new-invite-link');
        $old = $made['invitation']->fresh();
        $this->assertNotNull($old->revoked_at);
        $this->assertNull($old->token_hash);
        $fresh = Invitation::whereNull('revoked_at')->sole();
        $this->assertSame('swap@example.test', $fresh->email);
        $this->assertNull(app(Invitations::class)->forLink($made['key']), 'The old link stops working');

        $this->post(route('employer.invitations.revoke', $fresh), ['confirmed' => Confirmations::REVOKE_INVITATION])
            ->assertRedirect(route('employer.people').'#pending-invites');
        $this->assertNotNull($fresh->fresh()->revoked_at);
        $this->get(route('employer.people'))->assertSee('No pending invites');
    }

    public function test_the_link_check_uses_hash_equals(): void
    {
        $source = file_get_contents(app_path('Services/Invitations/Invitations.php'));
        // The link, the session fingerprint and the emailed proof (ADR 0047 step 10).
        $this->assertSame(3, substr_count($source, 'hash_equals('));
        $this->assertDoesNotMatchRegularExpression('/(?<!Audit)Log::/', $source);
    }

    public function test_sandbox_addresses_only_in_a_sandbox_and_never_a_demo_email(): void
    {
        $hr = $this->hrAdmin();
        config(['demo.accounts.employee.email' => 'demo.employee@example.test']);
        foreach (['someone@sandbox.invalid' => Invitations::LIVE_SANDBOX_EMAIL, 'demo.employee@example.test' => Invitations::DEMO_EMAIL] as $email => $why) {
            try {
                $this->makeInvite($hr, Role::EmployerAdmin, $email);
                $this->fail("{$email} was accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertSame($why, $e->getMessage());
            }
        }
    }
}
