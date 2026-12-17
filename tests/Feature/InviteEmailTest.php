<?php

namespace Tests\Feature;

use App\Enums\EmailSendStatus;
use App\Enums\Role;
use App\Mail\InviteEmail;
use App\Models\EmailSend;
use App\Models\Invitation;
use App\Models\User;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesEmployerApplications;
use Tests\Concerns\MakesInvitations;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/**
 * Invite links are emailed too (ADR 0047 step 10; essential). The emailed
 * link carries a proof the copy link doesn't, so accepting from the email
 * confirms the address and accepting from the copy link doesn't. With email
 * off, nothing is emailed and no proof is made: the page reads as before.
 */
class InviteEmailTest extends TestCase
{
    use FakesDcAddresses, MakesEmployerApplications, MakesInvitations, RefreshDatabase, SendsEmail;

    private const PASSWORD = 'a-long-fake-password-for-tests';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function inviteFromPeoplePage(string $email = 'wren.new@example.test'): InviteEmail
    {
        $this->hrAdmin();
        $row = $this->rosterRow();
        $this->post(route('employer.invitations.store'), ['role' => 'employee', 'email' => $email, 'employee_id' => $row->id])
            ->assertRedirect()->assertSessionHas('new_invitation_link');

        $sent = null;
        Mail::assertSent(InviteEmail::class, function (InviteEmail $m) use ($email, &$sent) {
            $sent = $m;

            return $m->hasTo($email);
        });
        Mail::assertSentCount(1);

        return $sent;
    }

    private function keyOf(string $link): string
    {
        return substr($link, strpos($link, '#') + 1);
    }

    private function acceptAsNew(string $key, string $email = 'wren.new@example.test'): User
    {
        auth()->logout();
        $this->openInvite($key)->assertRedirect(route('invite.show'));
        $this->post(route('invite.accept'), ['name' => 'Wren Okafor', 'email' => $email, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect();

        return User::where('email', $email)->firstOrFail();
    }

    public function test_the_link_is_emailed_once_and_the_copy_link_has_no_proof(): void
    {
        $this->emailOn();
        $mail = $this->inviteFromPeoplePage();

        $flashed = session('new_invitation_link');
        $this->assertSame('We also emailed this link to wren.new@example.test.', $flashed['emailed']);
        $this->assertMatchesRegularExpression('/#\d+\.[A-Za-z0-9]{48}$/', $flashed['url'], 'The copy link is id.token only');
        $this->assertMatchesRegularExpression('/#\d+\.[A-Za-z0-9]{48}\.[A-Za-z0-9]{32}$/', $mail->link, 'The emailed link adds the proof');
        $this->assertStringStartsWith($flashed['url'].'.', $mail->link);
        $this->assertSame(Role::Employee->label(), $mail->roleLabel);
        $this->assertNull($mail->unsubscribeUrl, 'Essential: no unsubscribe');
        $this->get(route('employer.people'))->assertSee('We also emailed this link to wren.new@example.test.');

        $invitation = Invitation::sole();
        $this->assertNotNull($invitation->email_proof_hash);
        $this->assertStringNotContainsString(substr($mail->link, -32), json_encode($invitation->getAttributes()), 'Only the hash of the proof is stored');
        $this->assertSame(EmailSendStatus::Sent, EmailSend::sole()->status);
    }

    public function test_accepting_from_the_email_confirms_the_address(): void
    {
        $this->emailOn();
        $mail = $this->inviteFromPeoplePage();

        $user = $this->acceptAsNew($this->keyOf($mail->link));

        $this->assertTrue($user->email_verification_required);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull(Invitation::sole()->email_proof_hash, 'Cleared once used');
    }

    public function test_accepting_from_the_copy_link_does_not(): void
    {
        $this->emailOn();
        $this->inviteFromPeoplePage();

        $user = $this->acceptAsNew($this->keyOf(session('new_invitation_link')['url']));

        $this->assertTrue($user->email_verification_required);
        $this->assertNull($user->email_verified_at);
    }

    public function test_a_wrong_proof_opens_the_invite_but_proves_nothing(): void
    {
        $this->emailOn();
        $this->inviteFromPeoplePage();

        $user = $this->acceptAsNew($this->keyOf(session('new_invitation_link')['url']).'.'.str_repeat('a', 32));

        $this->assertNull($user->email_verified_at);
    }

    public function test_an_existing_account_accepting_from_the_email_is_confirmed(): void
    {
        $this->emailOn();
        $existing = User::factory()->role(Role::Employee)->withoutMembership()->create(['email' => 'wren.new@example.test', 'email_verified_at' => null]);
        $mail = $this->inviteFromPeoplePage();
        auth()->logout();

        $this->actingAs($existing);
        $this->openInvite($this->keyOf($mail->link))->assertRedirect(route('invite.show'));
        $this->post(route('invite.accept'))->assertRedirect();

        $this->assertNotNull($existing->fresh()->email_verified_at);
        $this->assertFalse($existing->fresh()->email_verification_required, 'An existing account is never newly gated');
    }

    public function test_revoke_clears_the_proof_and_new_link_emails_again(): void
    {
        $this->emailOn();
        $this->inviteFromPeoplePage();
        $old = Invitation::sole();

        $this->post(route('employer.invitations.renew', $old), ['confirmed' => Confirmations::NEW_INVITATION_LINK])->assertRedirect();

        $this->assertNull($old->fresh()->email_proof_hash);
        $this->assertNull($old->fresh()->token_hash);
        Mail::assertSentCount(2);
        $this->assertNotNull(Invitation::whereNull('revoked_at')->sole()->email_proof_hash);
    }

    public function test_email_off_sends_nothing_makes_no_proof_and_reads_as_before(): void
    {
        $this->emailOff();
        $this->hrAdmin();
        $row = $this->rosterRow();
        $this->post(route('employer.invitations.store'), ['role' => 'employee', 'email' => 'wren.new@example.test', 'employee_id' => $row->id])->assertRedirect();

        Mail::assertNothingSent();
        $this->assertNull(session('new_invitation_link')['emailed']);
        $key = $this->keyOf(session('new_invitation_link')['url']);
        $this->assertNull(Invitation::sole()->email_proof_hash);
        $this->assertSame(0, EmailSend::count());
        $this->get(route('employer.people'))->assertSee('Send this link yourself.')->assertDontSee('We also emailed');

        $user = $this->acceptAsNew($key);
        $this->assertNull($user->email_verified_at);
    }

    public function test_approving_an_employer_application_emails_the_hr_admin_invite(): void
    {
        $this->emailOn();
        $this->fakeDcAddresses();
        $district = $this->realDistrict();
        [$application] = $this->submitEmployerApplication($district);

        $this->actingAs($this->bidAdminOf($district))
            ->post(route('bid-admin.employer-applications.approve', $application), ['reason' => 'Office checked, welcome aboard.', 'confirmed' => Confirmations::APPROVE_EMPLOYER_APPLICATION])
            ->assertRedirect();

        Mail::assertSent(InviteEmail::class, fn (InviteEmail $m) => $m->hasTo('jordan.ellis@calloway.example') && str_contains($m->subject ?? $m->envelope()->subject, 'Calloway'));
        Mail::assertSentCount(1);
        $this->assertSame('We also emailed this link to jordan.ellis@calloway.example.', session('new_invitation_link')['emailed']);
    }
}
