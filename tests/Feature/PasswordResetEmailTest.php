<?php

namespace Tests\Feature;

use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Http\Controllers\ChoosePasswordController;
use App\Http\Responses\GenericPasswordResetLinkResponse;
use App\Mail\PasswordResetEmail;
use App\Models\EmailSend;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\Concerns\SendsEmail;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/**
 * Password reset by email (ADR 0047 step 10): only while email is on, the
 * same answer for every address, throttled, a 30-minute link whose token
 * stays after # (never in a URL path), and a paste field that works without
 * JavaScript. Demo logins, judges and removed logins never get one.
 */
class PasswordResetEmailTest extends TestCase
{
    use RefreshDatabase, SendsEmail;

    private const NEW_PASSWORD = 'a-brand-new-fake-password';

    private function requestLink(string $email): PasswordResetEmail
    {
        $this->post('/forgot-password', ['email' => $email])->assertSessionHas('status', GenericPasswordResetLinkResponse::SENT);
        $sent = null;
        Mail::assertSent(PasswordResetEmail::class, function (PasswordResetEmail $m) use ($email, &$sent) {
            $sent = $m;

            return $m->hasTo($email);
        });

        return $sent;
    }

    private function tokenOf(PasswordResetEmail $mail): string
    {
        return substr($mail->link, strpos($mail->link, '#') + 1);
    }

    public function test_the_link_keeps_the_token_after_the_hash_and_lasts_30_minutes(): void
    {
        $this->emailOn();
        $user = User::factory()->create(['email' => 'pat.example@inbox.test']);

        $mail = $this->requestLink($user->email);

        $this->assertMatchesRegularExpression('#/password/new\#[A-Za-z0-9]{40,}$#', $mail->link);
        $this->assertStringNotContainsString('pat.example', $mail->link);
        $this->assertSame(30, $mail->minutes);
        $this->assertNull($mail->unsubscribeUrl, 'Essential: no unsubscribe');
    }

    public function test_every_address_gets_the_same_answer(): void
    {
        $this->emailOn();
        config(['demo.accounts.employee.email' => 'shared.demo@inbox.test']);
        User::factory()->create(['email' => 'shared.demo@inbox.test']);
        User::factory()->create(['role' => Role::Judge, 'reviewer_type' => ReviewerType::ContestJudge, 'email' => 'a.judge@inbox.test']);
        $removed = User::factory()->create(['email' => 'removed@inbox.test']);
        $removed->forceFill(['revoked_at' => now()])->save();
        User::factory()->create(['email' => 'real.person@inbox.test']);

        foreach (['nobody@inbox.test', 'shared.demo@inbox.test', 'a.judge@inbox.test', 'removed@inbox.test', 'real.person@inbox.test', 'someone@farragutgrind.com'] as $email) {
            $this->post('/forgot-password', ['email' => $email])->assertRedirect()
                ->assertSessionHas('status', GenericPasswordResetLinkResponse::SENT)->assertSessionHasNoErrors();
        }

        Mail::assertSent(PasswordResetEmail::class, 1);
        Mail::assertSent(PasswordResetEmail::class, fn (PasswordResetEmail $m) => $m->hasTo('real.person@inbox.test'));
    }

    public function test_a_second_request_within_a_minute_sends_nothing_more_but_answers_the_same(): void
    {
        $this->emailOn();
        $user = User::factory()->create(['email' => 'person7@inbox.test']);
        $this->requestLink($user->email);

        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHas('status', GenericPasswordResetLinkResponse::SENT);

        Mail::assertSent(PasswordResetEmail::class, 1);
    }

    public function test_choosing_a_new_password_with_the_token_from_the_hash(): void
    {
        $this->emailOn();
        $user = User::factory()->create(['email' => 'person6@inbox.test', 'email_verification_required' => true, 'email_verified_at' => null]);
        $token = $this->tokenOf($this->requestLink($user->email));

        $this->get(route('password.choose'))->assertOk()->assertSee('data-reset-link', false)->assertSee('Link from your email');
        $this->post(route('password.choose.store'), ['token' => $token, 'email' => $user->email, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD])
            ->assertRedirect(route('login'));

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
        $this->assertNotNull($user->fresh()->email_verified_at, 'The link reached the inbox');
    }

    public function test_without_javascript_the_pasted_link_works(): void
    {
        $this->emailOn();
        $user = User::factory()->create(['email' => 'person8@inbox.test']);
        $mail = $this->requestLink($user->email);

        $this->post(route('password.choose.store'), ['token' => '', 'reset_link' => $mail->link, 'email' => $user->email, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD])
            ->assertRedirect(route('login'));

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    public function test_a_mistake_keeps_the_token_in_the_page_never_the_session_or_the_pasted_link(): void
    {
        $this->emailOn();
        $user = User::factory()->create(['email' => 'person9@inbox.test']);
        $mail = $this->requestLink($user->email);
        $token = $this->tokenOf($mail);

        $page = $this->post(route('password.choose.store'), ['reset_link' => $mail->link, 'email' => $user->email, 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertStatus(422)->assertHeader('Cache-Control', 'no-store, private');

        $page->assertSee('value="'.$token.'"', false);
        $this->assertSame(1, substr_count($page->getContent(), $token), 'Only in the hidden field, never echoed in the paste box');
        $this->assertStringNotContainsString($token, json_encode(session()->all()));

        $this->post(route('password.choose.store'), ['email' => $user->email, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD])
            ->assertStatus(422)->assertSee(ChoosePasswordController::PASTE_THE_LINK);
    }

    public function test_a_wrong_token_or_another_address_gets_one_plain_answer(): void
    {
        $this->emailOn();
        $user = User::factory()->create(['email' => 'person10@inbox.test']);
        $other = User::factory()->create(['email' => 'person11@inbox.test']);
        $token = $this->tokenOf($this->requestLink($user->email));

        foreach ([[str_repeat('x', 64), $user->email], [$token, $other->email], [$token, 'nobody@inbox.test']] as [$t, $email]) {
            $this->post(route('password.choose.store'), ['token' => $t, 'email' => $email, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD])
                ->assertStatus(422)->assertSee(e(ChoosePasswordController::LINK_NOT_VALID), false);
        }
        $this->assertFalse(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    public function test_the_link_expires_after_30_minutes(): void
    {
        $this->emailOn();
        $user = User::factory()->create(['email' => 'person12@inbox.test']);
        $token = $this->tokenOf($this->requestLink($user->email));

        $this->travel(31)->minutes();
        $this->post(route('password.choose.store'), ['token' => $token, 'email' => $user->email, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD])
            ->assertStatus(422);
        $this->assertFalse(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    public function test_choosing_is_throttled(): void
    {
        $this->emailOn();
        foreach (range(1, 10) as $i) {
            $this->post(route('password.choose.store'), ['email' => 'x@inbox.test'])->assertStatus(422);
        }
        $this->post(route('password.choose.store'), ['email' => 'x@inbox.test'])->assertTooManyRequests();
    }

    public function test_the_page_passes_the_accessibility_checks_with_and_without_errors(): void
    {
        $this->emailOn();

        $this->assertSame([], AccessibilityAudit::problems($this->get(route('password.choose'))->assertOk()->getContent()));
        $this->assertSame([], AccessibilityAudit::problems($this->post(route('password.choose.store'), [])->assertStatus(422)->getContent()));
    }

    public function test_the_platform_admin_login_gets_the_same_answer_and_no_email(): void
    {
        $this->emailOn();
        config(['demo.accounts.platform_admin.email' => 'the.admin@inbox.test']);
        $admin = User::factory()->role(Role::PlatformAdmin)->create(['email' => 'the.admin@inbox.test']);

        $this->get('/login')->assertSee('data-platform-admin-password-note', false)->assertSee('set in the Beanstalk environment settings');
        $this->get('/forgot-password')->assertSee('data-platform-admin-password-note', false);
        $this->post('/forgot-password', ['email' => $admin->email])->assertSessionHas('status', GenericPasswordResetLinkResponse::SENT);

        Mail::assertNothingSent();
        $this->assertSame(0, EmailSend::count());
    }

    public function test_the_platform_admin_cant_reset_even_with_a_token(): void
    {
        $this->emailOn();
        config(['demo.accounts.platform_admin.email' => 'the.admin@inbox.test']);
        $admin = User::factory()->role(Role::PlatformAdmin)->create(['email' => 'the.admin@inbox.test']);
        $token = Password::broker()->createToken($admin);

        $this->post(route('password.choose.store'), ['token' => $token, 'email' => $admin->email, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD])
            ->assertStatus(422)->assertSee(e(ChoosePasswordController::LINK_NOT_VALID), false);
        $this->assertFalse(Hash::check(self::NEW_PASSWORD, $admin->fresh()->password));
    }

    public function test_your_account_tells_the_platform_admin_a_password_change_lasts_only_until_the_next_deploy(): void
    {
        config(['demo.accounts.platform_admin.email' => 'the.admin@inbox.test']);
        $admin = User::factory()->role(Role::PlatformAdmin)->create(['email' => 'the.admin@inbox.test']);
        $other = User::factory()->role(Role::PlatformAdmin)->create(['email' => 'another.admin@inbox.test']);

        foreach ([true, false] as $on) {
            $on ? $this->emailOn() : $this->emailOff();
            $this->actingAs($admin)->get(route('account'))->assertOk()->assertSee('Change your password')
                ->assertSee('data-platform-admin-password-note', false)->assertSee('lasts only until the next deploy');
        }
        $this->actingAs($other)->get(route('account'))->assertOk()->assertSee('Change your password')->assertDontSee('data-platform-admin-password-note', false);
    }

    public function test_email_off_reads_as_before_and_sends_nothing(): void
    {
        $this->emailOff();
        $user = User::factory()->create(['email' => 'person13@inbox.test']);

        $this->get('/login')->assertSee('Contact the admin to reset your password.')->assertDontSee('Forgot password?')->assertDontSee('data-platform-admin-password-note', false);
        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHas('status', GenericPasswordResetLinkResponse::OFF);
        Mail::assertNothingSent();
        $this->get(route('password.choose'))->assertNotFound();
        $this->post(route('password.choose.store'), [])->assertNotFound();
    }
}
