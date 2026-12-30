<?php

namespace Tests\Feature;

use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Http\Controllers\Districts\ApplyController;
use App\Http\Middleware\EnsureEmailVerified;
use App\Mail\VerifyEmail;
use App\Models\Invitation;
use App\Models\User;
use App\Services\Email\EmailVerification;
use App\Support\Confirmations;
use App\Support\EmailHash;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesInvitations;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/**
 * Email confirmation (ADR 0047 step 10): a new account from an invite's
 * copy link or a merchant application confirms its address before it can
 * buy, give, invite, accept the employer terms or set up payouts. Never
 * demo logins, judges or older accounts; nobody while email is off.
 */
class EmailVerificationTest extends TestCase
{
    use FakesDcAddresses, MakesApplications, MakesInvitations, RefreshDatabase, SendsEmail;

    private const PASSWORD = 'a-long-fake-password-for-tests';

    /** Every route that waits for a confirmed address. */
    private const GATED = [
        'employer.purchases.store', 'employer.purchases.pay', 'employer.purchases.checkout', 'employer.purchases.sandbox-return',
        'employer.allocations.store', 'employer.monthly.store', 'building.give.store', 'employer.upload.invites', 'employer.invitations.store', 'employer.invitations.renew', 'employer.terms.accept',
        'bid-admin.invitations.store', 'bid-admin.invitations.renew', 'admin.invitations.store', 'admin.invitations.renew',
        'merchant.stripe.onboard',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    /** A new HR admin of the seeded employer, made from the copy link, signed in. */
    private function newHrAdminFromCopyLink(): User
    {
        $made = $this->makeInvite($this->hrAdmin(), Role::EmployerAdmin, 'casey.new@inbox.test');
        auth()->logout();
        $this->openInvite($made['key']);
        $this->post(route('invite.accept'), ['name' => 'Casey New', 'email' => 'casey.new@inbox.test', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect();

        $user = User::where('email', 'casey.new@inbox.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->actingAs($user);   // and has set up two-step sign-in (ADR 0056)

        return $user;
    }

    public function test_the_gate_is_on_exactly_the_listed_routes(): void
    {
        $gated = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => in_array(EnsureEmailVerified::class, $r->gatherMiddleware(), true))
            ->map(fn ($r) => $r->getName())->sort()->values()->all();
        $expected = self::GATED;
        sort($expected);

        $this->assertSame($expected, $gated);
    }

    public function test_a_new_account_from_the_copy_link_gets_one_email_and_waits(): void
    {
        $this->emailOn();
        $user = $this->newHrAdminFromCopyLink();

        Mail::assertSent(VerifyEmail::class, fn (VerifyEmail $m) => $m->hasTo('casey.new@inbox.test'));
        Mail::assertSentCount(1);
        $this->assertTrue(EmailVerification::mustConfirm($user));

        $this->get(route('employer.dashboard'))->assertOk()
            ->assertSee('data-email-verification-banner', false)->assertSee('c…@inbox.test')->assertSee('Resend the link');
        $this->from(route('employer.dashboard'))->post(route('employer.purchases.store'), ['amount' => '100.00'])
            ->assertRedirect(route('employer.dashboard'))->assertSessionHas('error', EmailVerification::NEEDED);
        $this->postJson(route('employer.allocations.store'), [])->assertForbidden()->assertJson(['message' => EmailVerification::NEEDED]);
        $this->post(route('employer.invitations.store'), ['role' => 'employer_admin', 'email' => 'x@inbox.test'])->assertSessionHas('error', EmailVerification::NEEDED);
        $this->post(route('employer.terms.accept'))->assertSessionHas('error', EmailVerification::NEEDED);
        $this->assertSame(1, Invitation::count(), 'Nothing was made');
    }

    public function test_stopping_and_revoking_never_wait(): void
    {
        $this->emailOn();
        $hr = $this->hrAdmin();
        $made = $this->makeInvite($hr, Role::Employee, 'someone.pending@inbox.test');
        $hr->forceFill(['email_verification_required' => true, 'email_verified_at' => null])->save();

        $this->post(route('employer.invitations.revoke', $made['invitation']), ['confirmed' => Confirmations::REVOKE_INVITATION])
            ->assertSessionMissing('error');
        $this->assertNotNull($made['invitation']->fresh()->revoked_at);
    }

    public function test_the_emailed_link_confirms_and_opens_the_gate(): void
    {
        $this->emailOn();
        $user = $this->newHrAdminFromCopyLink();
        $link = null;
        Mail::assertSent(VerifyEmail::class, function (VerifyEmail $m) use (&$link) {
            $link = $m->link;

            return true;
        });

        $this->get($link)->assertRedirect(route('dashboard'))->assertSessionHas('status', 'Thanks: your email address is confirmed.');

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertFalse(EmailVerification::mustConfirm($user->fresh()));
        $this->get(route('employer.dashboard'))->assertDontSee('data-email-verification-banner', false);
        $this->post(route('employer.terms.accept'))->assertSessionMissing('error');
    }

    public function test_the_link_must_be_signed_fresh_for_this_login_and_this_address(): void
    {
        $this->emailOn();
        $user = $this->newHrAdminFromCopyLink();
        $link = EmailVerification::link($user);

        $this->get($link.'x')->assertForbidden();   // tampered signature
        $this->travel(EmailVerification::LINK_MINUTES + 1)->minutes();
        $this->get($link)->assertForbidden();        // expired
        $this->travelBack();

        $other = User::factory()->role(Role::Employee)->create();
        $this->actingAs($other)->get(EmailVerification::link($user))->assertSessionHas('error');
        $this->assertNull($user->fresh()->email_verified_at);

        $stale = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => EmailHash::of('old.address@inbox.test')]);
        $this->actingAs($user)->get($stale)->assertSessionHas('error');
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_resend_sends_one_and_is_throttled(): void
    {
        $this->emailOn();
        $this->newHrAdminFromCopyLink();

        foreach (range(1, 3) as $i) {
            $this->post(route('verification.send'))->assertRedirect()->assertSessionHas('status');
        }
        $this->post(route('verification.send'))->assertTooManyRequests();
        Mail::assertSentCount(4);   // the first, plus three resends
    }

    public function test_demo_logins_judges_and_older_accounts_never_wait(): void
    {
        $this->emailOn();
        config(['demo.accounts.employer_admin.email' => 'shared.hr@inbox.test']);
        $shared = User::factory()->role(Role::EmployerAdmin)->create(['email' => 'shared.hr@inbox.test', 'email_verification_required' => true, 'email_verified_at' => null]);
        $judge = User::factory()->role(Role::Judge)->create(['reviewer_type' => ReviewerType::ContestJudge, 'email_verification_required' => true, 'email_verified_at' => null]);
        $older = User::factory()->role(Role::EmployerAdmin)->create(['email_verified_at' => null]);

        foreach ([$shared, $judge, $older] as $user) {
            $this->assertFalse(EmailVerification::mustConfirm($user), $user->email);
        }
    }

    public function test_email_off_nobody_waits_and_the_routes_are_gone(): void
    {
        $this->emailOff();
        $user = $this->newHrAdminFromCopyLink();

        $this->assertTrue($user->email_verification_required);
        $this->assertFalse(EmailVerification::mustConfirm($user));
        Mail::assertNothingSent();
        $this->get(route('employer.dashboard'))->assertDontSee('data-email-verification-banner', false);
        $this->post(route('employer.terms.accept'))->assertSessionMissing('error');
        $this->get(EmailVerification::link($user))->assertNotFound();
        $this->post(route('verification.send'))->assertNotFound();
    }

    public function test_a_merchant_from_an_application_confirms_before_payouts(): void
    {
        $this->emailOn();
        $this->fakeDcAddresses();
        $this->eligibilityReply();
        $application = $this->approved(['contact_email' => 'new.shop@inbox.test']);

        $this->withSession([ApplyController::SESSION_KEY => $application->id])
            ->post(route('apply.status.sign-in'))->assertRedirect(route('merchant.dashboard'))
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'confirm your email'));

        $user = User::where('email', 'new.shop@inbox.test')->sole();
        $this->assertTrue($user->email_verification_required);
        Mail::assertSent(VerifyEmail::class, fn (VerifyEmail $m) => $m->hasTo('new.shop@inbox.test'));
        $this->post(route('merchant.stripe.onboard'))->assertSessionHas('error', EmailVerification::NEEDED);
    }

    public function test_the_verify_link_never_names_the_address(): void
    {
        $user = User::factory()->create(['email' => 'private.person+tag@inbox.test']);
        $link = EmailVerification::link($user);

        $this->assertStringNotContainsString('private.person', $link);
        $this->assertStringNotContainsString(rawurlencode('private.person+tag@inbox.test'), $link);
    }
}
