<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations\Invitations;
use App\Support\Confirmations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/**
 * Invites inside "Try it yourself" (ADR 0047 step 6): the shared HR login
 * can invite here, the invite, the new login and its membership exist only
 * in the sandbox's file, accepting in the same browser signs the shared
 * session in as the new person, and the role bar still works afterwards.
 */
class SandboxInvitationTest extends TestCase
{
    use RefreshDatabase, UsesSandboxes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandboxes();
    }

    public function test_create_accept_and_revoke_inside_a_sandbox(): void
    {
        $this->startSandbox();
        $this->switchRole('employer');
        $liveUsers = User::count();
        $already = $this->insideSandbox(fn () => Invitation::count());   // the demo buildings' open invites

        $this->sandboxGet(route('employer.people'))->assertOk()->assertSee('Make invite link')->assertSee('@sandbox.invalid');
        $this->sandboxPost(route('employer.roster.store'), ['display_name' => 'Ivy Sandbox'])->assertRedirect();
        $row = $this->insideSandbox(fn () => Employee::where('display_name', 'Ivy Sandbox')->sole());

        $this->sandboxPost(route('employer.invitations.store'), ['role' => 'employee', 'email' => 'someone@example.com', 'employee_id' => $row->id])
            ->assertSessionHasErrorsIn('invite', ['email' => Invitations::SANDBOX_EMAIL]);
        $made = $this->sandboxPost(route('employer.invitations.store'), ['role' => 'employee', 'email' => 'ivy@sandbox.invalid', 'employee_id' => $row->id])
            ->assertRedirect(route('employer.people').'#new-invite-link');
        $link = $made->getSession()->get('new_invitation_link')['url'];
        $this->assertSame(0, Invitation::count(), 'Nothing on the live database');
        $this->assertSame($already + 1, $this->insideSandbox(fn () => Invitation::count()));

        // A second invite to revoke.
        $this->sandboxPost(route('employer.invitations.store'), ['role' => 'employer_admin', 'email' => 'second.hr@sandbox.invalid']);
        $second = $this->insideSandbox(fn () => Invitation::where('email', 'second.hr@sandbox.invalid')->sole());
        $this->sandboxPost(route('employer.invitations.revoke', $second), ['confirmed' => Confirmations::REVOKE_INVITATION])->assertRedirect();
        $this->assertNotNull($this->insideSandbox(fn () => $second->fresh()->revoked_at));

        // Accept in the same browser: a name only, then the wallet as the new person.
        $this->sandboxPost(route('invite.open'), ['link' => substr($link, strpos($link, '#') + 1)])->assertRedirect(route('invite.show'));
        $this->sandboxGet(route('invite.show'))->assertOk()->assertSee('Name for this made-up login')->assertDontSee('Password');
        $this->sandboxPost(route('invite.accept'), ['name' => 'Ivy Sandbox'])->assertRedirect(route('employee.wallet'));
        $this->sandboxGet(route('employee.wallet'))->assertOk();

        $ivy = $this->insideSandbox(fn () => User::where('email', 'ivy@sandbox.invalid')->sole());
        $this->assertSame($ivy->id, $this->insideSandbox(fn () => $row->fresh()->user_id));
        $this->assertSame(1, $this->insideSandbox(fn () => OrganizationMembership::where('user_id', $ivy->id)->count()));
        $this->assertSame($liveUsers, User::count(), 'No live login');
        $this->assertFalse(User::where('email', 'ivy@sandbox.invalid')->exists());

        // The role bar still works.
        $this->switchRole('employer');
        $this->sandboxGet(route('employer.people'))->assertOk()->assertSee($row->publicLabel());
    }
}
