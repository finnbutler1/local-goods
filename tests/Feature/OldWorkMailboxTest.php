<?php

namespace Tests\Feature;

use App\Enums\EmailSendStatus;
use App\Enums\Role;
use App\Http\Controllers\ChoosePasswordController;
use App\Http\Responses\GenericPasswordResetLinkResponse;
use App\Mail\PasswordResetEmail;
use App\Mail\PaymentDecidedEmail;
use App\Mail\VerifyEmail;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Auth\SignInEmail;
use App\Services\Email\Outbox;
use App\Services\EmployeeLeaving;
use App\Services\Invitations\Invitations;
use App\Services\Memberships\RevokeMembership;
use App\Services\Reviews\DecisionEmails;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use InvalidArgumentException;
use Tests\Concerns\MakesInvitations;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/**
 * The gap Finn found (2026-12-30): after someone leaves, their old employer
 * reads their work mailbox. This test plays that employer. They have the HR
 * admin login, every email ever sent to the work address, and all the time in
 * the world, but not the person's password. None of it may open the wallet.
 */
class OldWorkMailboxTest extends TestCase
{
    use MakesInvitations, RefreshDatabase, SeedsOnAFixedDate, SendsEmail;

    private const WORK = 'pat.worker@oldjob.test';

    private Employer $employer;

    private User $hr;

    private Employee $wallet;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->emailOn();
        $this->employer = Employer::orderBy('id')->firstOrFail();
        $this->wallet = $this->employer->employees()->whereNull('user_id')->orderByDesc('id')->firstOrFail();
        $this->person = User::factory()->role(Role::Employee)->create(['email' => self::WORK, 'name' => 'Pat Worker']);
        $this->wallet->update(['user_id' => $this->person->id]);
        OrganizationMembership::ensure($this->person, Role::Employee, $this->employer);
        $this->hr = $this->hrAdmin();
    }

    private function leaves(): void
    {
        $this->actingAs($this->hr)->post(route('employer.roster.left', $this->wallet), ['confirmed' => Confirmations::EMPLOYEE_LEFT])->assertRedirect();
        $this->signedOut();
    }

    private function signedOut(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    /** "Forgot password?" for the work address. Returns the token if a link was sent to that mailbox. */
    private function askForReset(string $email = self::WORK): ?string
    {
        $this->travel(2)->minutes();   // one a minute
        $before = Mail::sent(PasswordResetEmail::class)->count();
        $this->post('/forgot-password', ['email' => $email])->assertSessionHas('status', GenericPasswordResetLinkResponse::SENT);
        $new = Mail::sent(PasswordResetEmail::class)->slice($before)->first(fn (PasswordResetEmail $m) => $m->hasTo($email));

        return $new === null ? null : substr($new->link, strpos($new->link, '#') + 1);
    }

    private function useReset(string $token, string $email = self::WORK)
    {
        return $this->post(route('password.choose.store'), ['token' => $token, 'email' => $email, 'password' => 'the-old-employer-1', 'password_confirmation' => 'the-old-employer-1']);
    }

    private function assertStillTheirs(): void
    {
        $this->signedOut();
        $this->post('/login', ['email' => $this->person->fresh()->email, 'password' => 'the-old-employer-1']);
        $this->assertGuest();
        $this->post('/login', ['email' => $this->person->fresh()->email, 'password' => 'password']);
        $this->assertAuthenticatedAs($this->person);
        $this->signedOut();
        $this->assertSame($this->person->id, $this->wallet->fresh()->user_id);
    }

    public function test_the_gap_was_real_a_reset_works_while_they_still_work_there(): void
    {
        $this->signedOut();
        $this->useReset((string) $this->askForReset())->assertRedirect(route('login'));
        $this->post('/login', ['email' => self::WORK, 'password' => 'the-old-employer-1']);
        $this->assertAuthenticatedAs($this->person);
    }

    public function test_no_new_reset_link_and_the_page_says_the_same(): void
    {
        $this->leaves();
        $this->assertNull($this->askForReset());
        $this->assertNull($this->askForReset(strtoupper(self::WORK)));
        Mail::assertNotSent(PasswordResetEmail::class);
        $this->assertStillTheirs();
    }

    public function test_a_reset_link_sent_before_they_left_stops_working(): void
    {
        $this->signedOut();
        $token = $this->askForReset();
        $this->assertNotNull($token);
        $this->leaves();

        $this->useReset($token)->assertStatus(422)->assertSee(ChoosePasswordController::LINK_NOT_VALID);
        $this->post('/reset-password', ['token' => $token, 'email' => self::WORK, 'password' => 'the-old-employer-1', 'password_confirmation' => 'the-old-employer-1'])->assertSessionHasErrors();
        // Even a token that is still good, as if it were made at the same moment HR pressed the button.
        $this->useReset(Password::broker()->createToken($this->person->fresh()))->assertStatus(422);
        $this->assertStillTheirs();
    }

    public function test_theyre_back_reopens_nothing(): void
    {
        $this->leaves();
        app(EmployeeLeaving::class)->back($this->wallet->fresh(), $this->hr);
        $this->assertNull($this->askForReset());
        $this->useReset(Password::broker()->createToken($this->person->fresh()))->assertStatus(422);
        // Off and on again as often as they like.
        app(EmployeeLeaving::class)->left($this->wallet->fresh(), $this->hr);
        app(EmployeeLeaving::class)->back($this->wallet->fresh(), $this->hr);
        $this->assertNull($this->askForReset());
        $this->assertStillTheirs();

        app(SignInEmail::class)->trustAgain($this->person->fresh());   // the person, signed in (SignInEmailTest)
        $this->assertNotNull($this->askForReset());
    }

    public function test_removing_access_instead_closes_the_same_doors(): void
    {
        $this->signedOut();
        $token = $this->askForReset();
        app(RevokeMembership::class)->revoke($this->person->memberships()->sole(), $this->hr, 'Fake test reason');
        $this->useReset((string) $token)->assertStatus(422);
        $this->assertNull($this->askForReset());
    }

    /** HR invites the wallet again, at the work address or one of its own: only the person's own login can use it. */
    public function test_an_invite_for_the_wallet_only_ever_opens_for_its_own_login(): void
    {
        app(RevokeMembership::class)->revoke($this->person->memberships()->sole(), $this->hr, 'Fake test reason');

        foreach ([self::WORK, 'hr.picked@oldjob.test'] as $address) {
            $made = $this->makeInvite($this->hr->fresh(), Role::Employee, $address, $this->wallet->fresh());
            $this->signedOut();
            $this->openInvite($made['key'])->assertRedirect(route('invite.show'));
            $this->get(route('invite.show'))->assertOk()->assertSee('You already have a wallet here')->assertDontSee('Create my account');
            $this->post(route('invite.accept'), ['name' => 'Not Pat', 'email' => $address, 'password' => 'the-old-employer-1', 'password_confirmation' => 'the-old-employer-1'])->assertRedirect(route('invite.show'));
            $this->assertGuest();
            // Another login of theirs, even one with that very address.
            $theirs = User::firstWhere('email', $address === self::WORK ? 'other@oldjob.test' : $address) ?? User::factory()->role(Role::Employee)->withoutMembership()->create(['email' => $address === self::WORK ? 'other@oldjob.test' : $address]);
            $this->be($theirs)->post(route('invite.accept'))->assertRedirect(route('invite.show'));
            $this->get(route('invite.show'))->assertSee('a wallet that belongs to another account')->assertDontSee($address === self::WORK ? 'zzz' : self::WORK);
            $this->assertNull(Invitation::find($made['invitation']->id)->accepted_at);
            $this->signedOut();
            app(Invitations::class)->revoke($made['invitation']->fresh(), $this->hr->fresh());
        }

        // The person can, with their own password, whichever address HR typed.
        $made = $this->makeInvite($this->hr->fresh(), Role::Employee, 'hr.picked@oldjob.test', $this->wallet->fresh());
        app(Invitations::class)->accept($made['invitation'], $this->person->fresh());
        $this->assertTrue($this->person->memberships()->sole()->isActive());
        $this->assertSame(self::WORK, $this->person->fresh()->email);
    }

    public function test_open_invites_stop_and_someone_who_never_signed_in_cant_be_invited(): void
    {
        $never = $this->rosterRow();
        $made = $this->makeInvite($this->hr, Role::Employee, 'never.in@oldjob.test', $never);
        app(EmployeeLeaving::class)->left($never, $this->hr);

        $this->signedOut();
        $this->openInvite($made['key'])->assertNotFound();
        $this->assertNotNull($made['invitation']->fresh()->revoked_at);
        try {
            $this->makeInvite($this->hr->fresh(), Role::Employee, 'hr.picked@oldjob.test', $never->fresh());
            $this->fail('HR invited an address of its own to the wallet of someone who left.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(Invitations::LEFT_WITHOUT_LOGIN, $e->getMessage());
        }
        $this->actingAs($this->hr->fresh())->get(route('employer.people'))->assertOk();
        $this->post(route('employer.invitations.store'), ['role' => 'employee', 'email' => 'hr.picked@oldjob.test', 'employee_id' => $never->id])->assertSessionHasErrors('employee_id', null, 'invite');
        $this->assertNull($never->fresh()->user_id);
    }

    public function test_notices_still_go_there_but_nothing_that_opens_the_account(): void
    {
        $payment = Redemption::where('employee_id', $this->wallet->id)->firstOrFail();
        app(DecisionEmails::class)->decided($payment);
        Mail::assertSent(PaymentDecidedEmail::class, fn ($m) => $m->hasTo(self::WORK));
        $this->leaves();

        $outbox = app(Outbox::class);
        $this->assertSame(EmailSendStatus::Refused, $outbox->send(new PasswordResetEmail('https://example.test/#fake', 30), self::WORK));
        $this->assertSame(EmailSendStatus::Refused, $outbox->send(new VerifyEmail('https://example.test/#fake', 30), self::WORK, $this->person->fresh()));
        // It would tell their old employer they still spend.
        app(DecisionEmails::class)->decided($payment);
        Mail::assertSent(PaymentDecidedEmail::class, 1);
    }

    /** "They've left" at the very moment a reset is being sent: the address is read again just before sending. */
    public function test_a_reset_asked_for_just_before_goes_nowhere(): void
    {
        $stale = User::find($this->person->id);
        app(EmployeeLeaving::class)->left($this->wallet, $this->hr);
        $stale->sendPasswordResetNotification('not-a-real-token');
        app(DeferredCallbackCollection::class)->invoke();
        Mail::assertNotSent(PasswordResetEmail::class);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }
}
