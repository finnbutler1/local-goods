<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\EmailCategory;
use App\Enums\Role;
use App\Mail\AddressInUseEmail;
use App\Mail\ConfirmSignInEmail;
use App\Mail\PasswordResetEmail;
use App\Mail\SignInNoticeEmail;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\SignInEmailChange;
use App\Models\User;
use App\Services\Auth\SignInEmail;
use App\Services\Auth\SignInEmailChanges;
use App\Services\Email\EmailOptOuts;
use App\Services\EmployeeLeaving;
use App\Support\CurrentOrganization;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\MakesInvitations;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/**
 * A person adds a personal email, or moves their sign-in to it (ADR 0061):
 * their password, a link to the new address opened while signed in, and a
 * notice with no link to the old one. HR sees nothing of it, and an address
 * that already has an account gives the same page.
 */
class SignInEmailTest extends TestCase
{
    use MakesInvitations, RefreshDatabase, SeedsOnAFixedDate, SendsEmail;

    private const WORK = 'pat.worker@oldjob.test';

    private const OWN = 'pat@inbox.test';

    private Employee $wallet;

    private User $person;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->emailOn();
        $employer = Employer::orderBy('id')->firstOrFail();
        $this->wallet = $employer->employees()->whereNull('user_id')->orderByDesc('id')->firstOrFail();
        $this->person = User::factory()->role(Role::Employee)->create(['email' => self::WORK, 'name' => 'Pat Worker']);
        $this->wallet->update(['user_id' => $this->person->id]);
        OrganizationMembership::ensure($this->person, Role::Employee, $employer);
        $this->hr = $this->hrAdmin();
        $this->actingAs($this->person);
    }

    private function ask(string $kind, string $email = self::OWN, string $password = 'password')
    {
        return $this->from(route('sign-in-email'))->post(route('sign-in-email.store'), ['kind' => $kind, 'new_email' => $email, 'sign_in_password' => $password]);
    }

    /** The link that went to an address, as id.token. */
    private function linkTo(string $email = self::OWN): string
    {
        $mail = Mail::sent(ConfirmSignInEmail::class)->last(fn (ConfirmSignInEmail $m) => $m->hasTo($email));

        return $mail->link;
    }

    private function resetsGoTo(string $typed): array
    {
        $this->travel(2)->minutes();
        $before = Mail::sent(PasswordResetEmail::class)->count();
        $this->app['auth']->forgetGuards();
        $this->post('/forgot-password', ['email' => $typed]);

        return Mail::sent(PasswordResetEmail::class)->slice($before)->flatMap(fn (PasswordResetEmail $m) => array_column($m->to, 'address'))->values()->all();
    }

    public function test_a_confirmed_personal_email_gets_every_reset_and_the_work_address_none(): void
    {
        $this->ask('personal')->assertRedirect(route('sign-in-email'))->assertSessionHas('notice', SignInEmailChanges::SENT);
        $this->assertNull(SignInEmail::personal($this->person->fresh()), 'Not before the link is opened');
        $this->assertStringContainsString('/account/sign-in-email/confirm#', $this->linkTo());
        $this->assertStringNotContainsString('@', $this->linkTo());

        $this->post(route('sign-in-email.confirm.store'), ['link' => $this->linkTo()])->assertSessionHas('status');
        $this->assertSame(self::OWN, SignInEmail::personal($this->person->fresh()));
        $this->assertSame(self::WORK, $this->person->fresh()->email, 'They sign in as before');
        Mail::assertSent(SignInNoticeEmail::class, 1);
        Mail::assertSent(SignInNoticeEmail::class, function (SignInNoticeEmail $m) {
            $this->assertStringNotContainsString(self::OWN, $m->render());
            $this->assertDoesNotMatchRegularExpression('/https?:|href=/', $m->render());

            return $m->hasTo(self::WORK) && $m->what === SignInNoticeEmail::CHANGED;
        });

        // Whichever address is typed, still working there or not, the link goes to the personal one.
        $this->assertSame([self::OWN], $this->resetsGoTo(self::WORK));
        $this->assertSame([self::OWN], $this->resetsGoTo(self::OWN));
        app(EmployeeLeaving::class)->left($this->wallet, $this->hr);
        $this->assertSame([self::OWN], $this->resetsGoTo(self::WORK));

        // And it works.
        $token = substr($link = Mail::sent(PasswordResetEmail::class)->last()->link, strpos($link, '#') + 1);
        $this->post(route('password.choose.store'), ['token' => $token, 'email' => self::OWN, 'password' => 'a-new-fake-password-1', 'password_confirmation' => 'a-new-fake-password-1'])->assertRedirect(route('login'));
        $this->post('/login', ['email' => self::WORK, 'password' => 'a-new-fake-password-1']);
        $this->assertAuthenticatedAs($this->person);
    }

    public function test_someone_who_left_moves_their_sign_in(): void
    {
        app(EmployeeLeaving::class)->left($this->wallet, $this->hr);
        EmailOptOuts::stop(self::WORK, EmailCategory::PaymentUpdates);
        $this->actingAs($this->person->fresh())->get(route('wallet'))->assertOk()->assertSee('Move your sign-in to your own email');
        $this->ask('move')->assertSessionHas('notice', SignInEmailChanges::SENT);
        $this->post(route('sign-in-email.confirm.store'), ['link' => $this->linkTo()])->assertRedirect(route('sign-in-email'))->assertSessionHas('status');

        $me = $this->person->fresh();
        $this->assertSame([self::OWN, self::OWN, null], [$me->email, $me->personal_email, $me->sign_in_email_untrusted_at]);
        $this->assertTrue(SignInEmail::isTheirOwn($me));
        $this->assertTrue(EmailOptOuts::isOptedOut(self::OWN, EmailCategory::PaymentUpdates), 'Turned-off emails stay off');
        $this->assertSame($me->id, $this->wallet->fresh()->user_id);

        // The old address opens nothing now, and "They're back", then left again, changes nothing for the new one.
        $this->assertSame([], $this->resetsGoTo(self::WORK));
        app(EmployeeLeaving::class)->back($this->wallet->fresh(), $this->hr);
        app(EmployeeLeaving::class)->left($this->wallet->fresh(), $this->hr);
        $this->assertSame([self::OWN], $this->resetsGoTo(self::OWN));
        $this->app['auth']->forgetGuards();
        $this->post('/login', ['email' => self::OWN, 'password' => 'password']);
        $this->assertAuthenticatedAs($me);
    }

    public function test_moving_to_a_confirmed_personal_email_needs_no_second_link(): void
    {
        $this->person->forceFill(['personal_email' => self::OWN, 'personal_email_confirmed_at' => now()])->save();
        $this->ask('move', self::OWN, 'wrong')->assertSessionHasErrors('sign_in_password', null, 'signInEmail');
        $this->ask('move')->assertSessionHas('status');
        $this->assertSame(self::OWN, $this->person->fresh()->email);
        Mail::assertNotSent(ConfirmSignInEmail::class);
        Mail::assertSent(SignInNoticeEmail::class, fn ($m) => $m->hasTo(self::WORK) && $m->what === SignInNoticeEmail::MOVED);
    }

    /** A signed-in work computer isn't enough, and neither is the link alone. */
    public function test_it_needs_the_password_and_the_same_login(): void
    {
        foreach (['personal', 'move'] as $kind) {
            $this->ask($kind, self::OWN, 'wrong')->assertSessionHasErrors('sign_in_password', null, 'signInEmail');
        }
        Mail::assertNothingSent();
        $this->assertSame(0, SignInEmailChange::count());

        $this->ask('move');
        $link = $this->linkTo();
        $this->app['auth']->forgetGuards();
        $this->get(route('sign-in-email.confirm'))->assertOk()->assertSee('Log in first')->assertDontSee('data-invite-link', false);
        $this->post(route('sign-in-email.confirm.store'), ['link' => $link])->assertRedirect(route('login'));

        $other = $this->employeeLogin('someone.else@inbox.test');
        $this->actingAs($other)->post(route('sign-in-email.confirm.store'), ['link' => $link])->assertSessionHas('error', SignInEmailChanges::NOT_VALID);
        $this->assertSame([self::WORK, 'someone.else@inbox.test'], [$this->person->fresh()->email, $other->fresh()->email]);

        // Late, replaced, stopped or used: it no longer works.
        $this->actingAs($this->person->fresh());
        $this->ask('move', 'second@inbox.test');
        $this->post(route('sign-in-email.confirm.store'), ['link' => $link])->assertSessionHas('error');
        $second = $this->linkTo('second@inbox.test');
        $this->travel(61)->minutes();
        $this->post(route('sign-in-email.confirm.store'), ['link' => $second])->assertSessionHas('error');
        $this->ask('move', 'third@inbox.test');
        $this->post(route('sign-in-email.stop'))->assertSessionHas('status');
        $this->post(route('sign-in-email.confirm.store'), ['link' => $this->linkTo('third@inbox.test')])->assertSessionHas('error');
        $this->assertSame(self::WORK, $this->person->fresh()->email);
    }

    /** Same page, same message, same row, same wait: only the address's own inbox is told. */
    public function test_an_address_in_use_looks_the_same(): void
    {
        $this->employeeLogin('taken@inbox.test')->forceFill(['personal_email' => 'taken.personal@inbox.test', 'personal_email_confirmed_at' => now()])->save();
        $seen = [];
        foreach (['free@inbox.test', 'taken@inbox.test', 'taken.personal@inbox.test', 'TAKEN@inbox.test'] as $address) {
            foreach (['personal', 'move'] as $kind) {
                $response = $this->ask($kind, $address)->assertRedirect(route('sign-in-email'))->assertSessionHasNoErrors();
                $page = preg_replace(['/nonce="[^"]+"/', '/name="(_token|request_key)" value="[^"]+"/', '/content="[A-Za-z0-9]{40}"/'], '', $this->get(route('sign-in-email'))->getContent());
                $seen[] = [$response->getStatusCode(), session('notice'), $page, SignInEmailChange::latest('id')->first()->only(['kind', 'completed_at', 'cancelled_at']) + ['kind' => '']];
                $this->withoutMiddleware(ThrottleRequests::class);
            }
        }
        foreach ($seen as $i => $one) {
            $this->assertSame($seen[$i % 2][1], $one[1]);
            $this->assertSame($seen[0][2], $one[2], 'The page gives it away');
        }
        Mail::assertSent(AddressInUseEmail::class, 6);
        Mail::assertNotSent(ConfirmSignInEmail::class, fn ($m) => ! $m->hasTo('free@inbox.test'));

        // Taken between the link and opening it: refused, nothing moves.
        $this->ask('move', 'race@inbox.test');
        $this->employeeLogin('race@inbox.test');
        $this->post(route('sign-in-email.confirm.store'), ['link' => $this->linkTo('race@inbox.test')])->assertSessionHas('error', SignInEmailChanges::CANT_USE);
        $this->assertSame(self::WORK, $this->person->fresh()->email);
    }

    public function test_the_wallet_invites_once_and_hr_never_sees_whether_they_did(): void
    {
        $this->get(route('explore'))->assertOk()->assertSee('data-personal-email-invite', false);
        $this->get(route('wallet'))->assertOk()->assertSee('data-personal-email-invite', false);
        $this->actingAs($this->hr)->get(route('employer.people'));   // lets the last message go by
        $people = fn () => preg_replace(['/nonce="[^"]+"/', '/value="[^"]{20,}"/', '/content="[A-Za-z0-9]{40}"/', '/data-token="[^"]+"/'], '', $this->actingAs($this->hr)->get(route('employer.people'))->assertOk()->getContent());
        $before = $people();

        $this->actingAs($this->person)->post(route('sign-in-email.later'))->assertRedirect(route('explore'));
        $this->get(route('explore'))->assertOk()->assertDontSee('data-personal-email-invite', false);
        $this->get(route('wallet'))->assertOk()->assertDontSee('data-personal-email-invite', false);
        $this->get(route('account'))->assertOk()->assertSee('Manage your sign-in email');

        $this->ask('move');
        $this->post(route('sign-in-email.confirm.store'), ['link' => $this->linkTo()]);
        $this->actingAs($this->hr)->get(route('employer.people'));
        $this->assertSame($before, $people());
    }

    public function test_only_the_person_can_say_the_address_is_theirs_again(): void
    {
        app(EmployeeLeaving::class)->left($this->wallet, $this->hr);
        $this->actingAs($this->person->fresh())->get(route('sign-in-email'))->assertOk()->assertSee('still yours to use?');
        $this->post(route('sign-in-email.trust'), ['mine' => '1', 'trust_password' => 'wrong'])->assertSessionHasErrors('trust_password', null, 'trustEmail');
        $this->post(route('sign-in-email.trust'), ['trust_password' => 'password'])->assertSessionHasErrors('mine', null, 'trustEmail');
        $this->assertNotNull($this->person->fresh()->sign_in_email_untrusted_at);
        $this->post(route('sign-in-email.trust'), ['mine' => '1', 'trust_password' => 'password'])->assertSessionHas('status');
        $this->assertSame([self::WORK], $this->resetsGoTo(self::WORK));
    }

    public function test_who_doesnt_have_the_page(): void
    {
        $this->get(route('sign-in-email'))->assertOk();
        $this->actingAs($this->signIn(Role::Merchant))->get(route('sign-in-email'))->assertNotFound();
        $this->actingAs($this->signIn(Role::PlatformAdmin))->get(route('sign-in-email'))->assertNotFound();
        config(['demo.accounts.employee.email' => self::WORK]);
        $this->actingAs($this->person)->get(route('sign-in-email'))->assertNotFound();
        $this->get(route('wallet'))->assertOk()->assertDontSee('data-personal-email-invite', false);
        config(['demo.accounts.employee.email' => 'nobody@inbox.test']);
        $this->emailOff();
        $this->get(route('sign-in-email'))->assertNotFound();
        $this->get(route('account'))->assertOk()->assertDontSee('Manage your sign-in email');
    }

    public function test_staff_with_a_wallet_are_in_the_audit_log(): void
    {
        $hr = $this->hr;
        $this->rosterRow()->update(['user_id' => $hr->id]);
        OrganizationMembership::ensure($hr, Role::Employee, $this->wallet->employer);
        $this->actingAs($hr)->withSession([CurrentOrganization::SESSION_KEY => $hr->memberships()->where('role', Role::Employee)->value('id')]);
        $this->ask('personal', 'hr.own@inbox.test')->assertSessionHasNoErrors();
        $this->post(route('sign-in-email.confirm.store'), ['link' => $this->linkTo('hr.own@inbox.test')])->assertSessionHas('status');
        $this->assertAudited(AuditAction::SignInEmailChanged, $hr, $hr, ['kind' => 'personal']);
    }

    public function test_the_purge_deletes_what_ended_and_keeps_what_is_open(): void
    {
        $this->ask('move');
        $this->artisan('sign-in-email-changes:purge')->expectsOutput('Deleted 0 sign-in email change(s) that ended more than 30 days ago.');
        $this->travel(29)->days();
        $this->artisan('sign-in-email-changes:purge')->expectsOutput('Deleted 0 sign-in email change(s) that ended more than 30 days ago.');
        $this->travel(2)->days();
        $this->artisan('sign-in-email-changes:purge', ['--dry-run' => true])->expectsOutput('Would delete 1 sign-in email change(s) that ended more than 30 days ago.');
        $this->artisan('sign-in-email-changes:purge')->expectsOutput('Deleted 1 sign-in email change(s) that ended more than 30 days ago.');
        $this->assertSame(0, SignInEmailChange::count());
    }

    private function employeeLogin(string $email): User
    {
        $row = $this->rosterRow();
        $user = User::factory()->role(Role::Employee)->create(['email' => $email]);
        $row->update(['user_id' => $user->id]);
        OrganizationMembership::ensure($user, Role::Employee, $row->employer);

        return $user;
    }
}
