<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Http\Controllers\OtherDevicesController;
use App\Http\Middleware\RequireTwoStepSignIn;
use App\Models\AdminAuditEvent;
use App\Models\User;
use App\Services\Auth\UserSessions;
use App\Services\Memberships\RevokeMembership;
use App\Services\ReviewerLinks;
use App\Services\Sandbox\Sandbox;
use App\Support\Confirmations;
use App\Support\RequiredTwoStep;
use Closure;
use Database\Seeders\DemoAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\RealSessions;
use Tests\Concerns\UsesSandboxes;
use Tests\Support\TestBrowser;
use Tests\TestCase;

/**
 * Logging out, or changing how an account signs in, ends old logins on the
 * server (ADR 0049): each test replays cookies copied beforehand.
 */
class EndedSessionsTest extends TestCase
{
    use DuringJudging, RealSessions, RefreshDatabase, UsesSandboxes;

    private const PASSWORD = 'fake-example-password-1';

    private const NEW_PASSWORD = 'fake-example-password-2';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useRealSessions();
    }

    private function staff(Role $role = Role::PlatformAdmin, array $attributes = []): User
    {
        $user = User::factory()->role($role)->create(['password' => self::PASSWORD] + $attributes);
        $this->giveMembership($user);
        if (app(RequiredTwoStep::class)->appliesTo($user)) {
            $this->turnOnTwoStep($user);
        }

        return $user;
    }

    /** Someone for whom two-step sign-in is optional, so "Keep me logged in" still works alone (ADR 0056). */
    private function shopOwner(): User
    {
        return $this->staff(Role::Merchant);
    }

    private function logIn(User $user, bool $remember = false): TestBrowser
    {
        $browser = $this->browserFor($user->email, self::PASSWORD, $remember);
        if ($user->fresh()->hasEnabledTwoFactorAuthentication()) {
            $browser->post('/two-factor-challenge', ['recovery_code' => $user->fresh()->recoveryCodes()[0]])->assertSessionHasNoErrors();
        }

        return $browser;
    }

    private function turnOnTwoStep(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => encrypt((new Google2FA)->generateSecretKey()),
            'two_factor_recovery_codes' => encrypt(json_encode(['fake-recovery-code-one', 'fake-recovery-code-two'])),
            'two_factor_confirmed_at' => now(),
        ])->save();
    }

    public function test_a_cookie_copied_before_logout_no_longer_works(): void
    {
        $browser = $this->logIn($this->shopOwner(), remember: true);
        $thief = $browser->copy();
        $thiefRemember = $this->rememberCookieOnly($browser);
        $this->assertTrue($thief->isSignedIn(), 'The copy works while the login is open.');

        $browser->post('/logout')->assertRedirect();

        $this->assertFalse($browser->isSignedIn());
        $this->assertFalse($thief->isSignedIn());
        $this->assertFalse($thiefRemember->isSignedIn());
    }

    public function test_for_staff_a_keep_me_logged_in_cookie_opens_nothing_without_a_code(): void
    {
        $user = $this->staff();
        $browser = $this->logIn($user, remember: true);
        $rememberOnly = $this->rememberCookieOnly($browser);
        $token = $user->fresh()->remember_token;

        $rememberOnly->get('/account')->assertRedirect(route('login'))->assertSessionHas('notice', RequireTwoStepSignIn::SIGN_IN_AGAIN);
        $this->assertFalse($rememberOnly->isSignedIn());
        $this->assertTrue($browser->isSignedIn(), 'The browser that gave a code is untouched.');
        $this->assertSame($token, $user->fresh()->remember_token);
        $this->assertSame(1, AdminAuditEvent::where('action', AuditAction::SignedIn)->count(), 'The cookie is not a sign-in');
    }

    public function test_logging_out_ends_only_that_browser_so_a_shared_login_stays_open_elsewhere(): void
    {
        $user = $this->staff(Role::BidAdmin, ['email' => config('demo.accounts.bid_admin.email')]);
        $one = $this->logIn($user);
        $two = $this->logIn($user);

        $one->post('/logout')->assertRedirect();

        $this->assertFalse($one->isSignedIn());
        $this->assertTrue($two->isSignedIn());
    }

    /** @return array<string, array{0: Closure(self, TestBrowser, User): void, 1?: bool}> */
    public static function changes(): array
    {
        return [
            'password change' => [fn (self $t, TestBrowser $b) => $b->request('PUT', '/user/password', [
                'current_password' => self::PASSWORD, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD,
            ])->assertSessionHasNoErrors()->assertSessionHas('status', 'password-updated')],
            'two-step on' => [function (self $t, TestBrowser $b, User $user) {
                $b->post('/user/confirm-password', ['password' => self::PASSWORD])->assertSessionHasNoErrors();
                $b->post('/user/two-factor-authentication')->assertRedirect();
                $code = (new Google2FA)->getCurrentOtp(decrypt($user->fresh()->two_factor_secret));
                $b->post('/user/confirmed-two-factor-authentication', ['code' => $code])->assertSessionHasNoErrors();
                $t->assertNotNull($user->fresh()->two_factor_confirmed_at);
                // The recovery codes, shown once, survive the new session id.
                $b->get('/account/two-step-sign-in')->assertOk()->assertSee('Your recovery codes');
            }],
            'two-step off' => [function (self $t, TestBrowser $b, User $user) {
                $t->turnOnTwoStep($user);
                $b->post('/user/confirm-password', ['password' => self::PASSWORD])->assertSessionHasNoErrors();
                $b->request('DELETE', '/user/two-factor-authentication', ['confirmed' => Confirmations::TURN_OFF_TWO_STEP])->assertRedirect();
                $t->assertNull($user->fresh()->two_factor_confirmed_at);
            }],
            'log out of all other devices' => [fn (self $t, TestBrowser $b) => $b->post('/account/log-out-other-devices', ['other_devices_password' => self::PASSWORD])
                ->assertRedirect(route('account'))->assertSessionHas('status', 'Logged out of all other devices. You are still logged in here.')],
        ];
    }

    #[DataProvider('changes')]
    public function test_a_change_ends_every_other_login_and_every_copied_cookie_but_not_this_browser(Closure $change): void
    {
        $user = $this->shopOwner();
        $bystander = $this->logIn($this->staff(Role::PlatformAdmin));
        $browser = $this->logIn($user, remember: true);
        $other = $this->logIn($user, remember: true);

        // A copy of this very browser's cookies names the same session: the new session id must shut it out too.
        $thief = $browser->copy();
        $thiefRemember = $this->rememberCookieOnly($browser);
        $otherRemember = $this->rememberCookieOnly($other);
        $this->assertTrue($thief->isSignedIn());
        $this->assertTrue($other->isSignedIn());

        $change($this, $browser, $user);

        $this->assertTrue($browser->isSignedIn(), 'The browser that made the change stays signed in.');
        $this->assertTrue($this->rememberCookieOnly($browser)->isSignedIn(), 'Its "Keep me signed in" still works.');
        $this->assertFalse($thief->isSignedIn());
        $this->assertFalse($thiefRemember->isSignedIn());
        $this->assertFalse($other->isSignedIn());
        $this->assertFalse($otherRemember->isSignedIn());
        $this->assertTrue($bystander->isSignedIn(), 'Nobody else is signed out.');
    }

    public function test_a_browser_that_never_asked_to_be_remembered_is_not_remembered_afterwards(): void
    {
        $browser = $this->logIn($this->shopOwner());

        $browser->post('/account/log-out-other-devices', ['other_devices_password' => self::PASSWORD])->assertRedirect();

        $this->assertNotContains(auth('web')->getRecallerName(), array_keys($browser->cookies));
        $this->assertTrue($browser->isSignedIn());
    }

    public function test_a_password_reset_ends_every_login(): void
    {
        $user = $this->staff(Role::EmployerAdmin);
        $one = $this->logIn($user, remember: true);
        $two = $this->logIn($user);
        $remember = $this->rememberCookieOnly($one);
        $this->assertTrue($one->isSignedIn());

        $this->browser()->post('/reset-password', [
            'token' => Password::broker()->createToken($user), 'email' => $user->email,
            'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
        $this->assertFalse($one->isSignedIn());
        $this->assertFalse($two->isSignedIn());
        $this->assertFalse($remember->isSignedIn());
    }

    public function test_cancelling_an_unfinished_two_step_setup_ends_nothing(): void
    {
        $user = $this->shopOwner();
        $browser = $this->logIn($user);
        $other = $this->logIn($user);
        $browser->post('/user/confirm-password', ['password' => self::PASSWORD]);
        $browser->post('/user/two-factor-authentication');
        $browser->request('DELETE', '/user/two-factor-authentication')->assertRedirect();

        $this->assertNull($user->fresh()->two_factor_secret);
        $this->assertTrue($other->isSignedIn());
    }

    public function test_turning_two_step_off_by_command_ends_every_login(): void
    {
        $user = $this->staff();
        $browser = $this->logIn($user);

        $this->artisan('auth:disable-two-step', ['email' => $user->email])->assertSuccessful();
        $this->assertTrue($browser->isSignedIn(), 'A dry run ends nothing.');

        $this->artisan('auth:disable-two-step', ['email' => $user->email, '--apply' => true])->assertSuccessful();
        $this->assertFalse($browser->isSignedIn());
    }

    public function test_a_deploy_ends_a_logins_sessions_only_when_its_password_changed(): void
    {
        config(['demo.accounts.platform_admin.email' => 'owner@inbox.test', 'demo.accounts.platform_admin.password' => self::PASSWORD]);
        (new DemoAccountSeeder)->run();
        $this->turnOnTwoStep($owner = User::where('email', 'owner@inbox.test')->firstOrFail());
        $browser = $this->logIn($owner);

        (new DemoAccountSeeder)->run();
        $this->assertTrue($browser->isSignedIn(), 'An ordinary deploy signs nobody out.');

        config(['demo.accounts.platform_admin.password' => self::NEW_PASSWORD]);
        (new DemoAccountSeeder)->run();
        $this->assertFalse($browser->isSignedIn());
    }

    public function test_log_out_of_all_other_devices_needs_the_right_password_and_is_throttled(): void
    {
        $user = $this->staff();
        $browser = $this->logIn($user);
        $other = $this->logIn($user);
        $browser->get('/account')->assertOk()->assertSee('Log out of all other devices');

        for ($i = 0; $i < 5; $i++) {
            $browser->post('/account/log-out-other-devices', ['other_devices_password' => $i === 0 ? '' : 'fake-wrong-password'])
                ->assertSessionHasErrors('other_devices_password', errorBag: 'otherDevices');
        }
        $browser->post('/account/log-out-other-devices', ['other_devices_password' => self::PASSWORD])->assertTooManyRequests();
        $this->assertTrue($other->isSignedIn());
    }

    public function test_shared_demo_logins_and_judges_never_see_or_use_it(): void
    {
        $shared = $this->staff(Role::BidAdmin, ['email' => config('demo.accounts.bid_admin.email')]);
        $one = $this->logIn($shared);
        $two = $this->logIn($shared);
        $one->get('/account')->assertOk()->assertDontSee('Log out of all other devices');
        $one->post('/account/log-out-other-devices', ['other_devices_password' => self::PASSWORD])->assertForbidden();
        $this->assertTrue($two->isSignedIn());

        $links = app(ReviewerLinks::class);
        $judge = User::factory()->role(Role::Judge)->create();
        $fragment = explode('#', $links->newLink($judge))[1];
        $reviewer = $this->browser();
        $reviewer->post('/judge-access', ['link' => $fragment])->assertRedirect();
        $reviewer->get('/account')->assertOk()->assertDontSee('Log out of all other devices');
        $reviewer->post('/account/log-out-other-devices', ['other_devices_password' => 'x'])->assertForbidden();
        $this->assertFalse(OtherDevicesController::mayUse($judge));

        // Read-only as before, and revoking still ends the session.
        $this->assertTrue($reviewer->isSignedIn());
        $links->revoke($judge->fresh());
        $this->assertFalse($reviewer->isSignedIn());
    }

    public function test_removing_the_last_membership_ends_access_on_the_next_request(): void
    {
        $admin = $this->staff();
        $hr = $this->staff(Role::BidAdmin);
        $browser = $this->logIn($hr);
        $this->assertTrue($browser->isSignedIn());

        $this->actingAs($admin);
        app(RevokeMembership::class)->revoke($hr->memberships()->orderBy('id')->firstOrFail(), $admin, 'Left the team');

        $browser->get('/account')->assertForbidden();
        $this->assertFalse($browser->isSignedIn());
    }

    public function test_logging_in_gives_a_new_session_id_and_the_cookie_keeps_its_flags(): void
    {
        config(['session.secure' => true]);   // as live (ProductionConfigTest)
        $browser = $this->browser();
        $browser->get('https://localhost/login')->assertOk();
        $name = config('session.cookie');
        $before = $browser->cookies[$name];
        $planted = $browser->copy();

        $response = $browser->post('https://localhost/login', ['email' => $this->shopOwner()->email, 'password' => self::PASSWORD]);

        $this->assertNotSame($before, $browser->cookies[$name]);
        $this->assertDatabaseMissing('sessions', ['id' => $before]);
        $this->assertNotSame(200, $planted->get('https://localhost/account')->getStatusCode(), 'A session id from before the login opens nothing.');
        $cookie = $response->getCookie($name, false);
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertNull($cookie->getDomain());
    }

    public function test_the_stored_record_has_no_ip_address_browser_string_or_readable_link(): void
    {
        $admin = $this->staff();
        $browser = $this->logIn($admin);
        $browser->post('/admin/reviewers', ['name' => 'Fake Reviewer', 'email' => 'fake.reviewer@inbox.test', 'reviewer_type' => ReviewerType::ContestJudge->value])
            ->assertSessionHas('new_reviewer_link');

        $row = DB::table('sessions')->where('user_id', $admin->id)->sole();
        $this->assertNull($row->ip_address);
        $this->assertNull($row->user_agent);
        $this->assertSame($browser->cookies[config('session.cookie')], $row->id);
        $stored = base64_decode($row->payload);
        $this->assertStringNotContainsString('judge-access', $stored);
        $this->assertStringNotContainsString('new_reviewer_link', $stored);
    }

    public function test_a_sandbox_login_and_a_live_login_with_the_same_id_never_affect_each_other(): void
    {
        $this->setUpSandboxes();
        $user = $this->staff();
        $live = $this->logIn($user);
        $visitor = $this->browser();
        $visitor->post('/sandbox/start')->assertRedirect(route('sandbox.home'));
        foreach (['employee', 'merchant', 'employer'] as $role) {
            $visitor->post('/sandbox/role', ['role' => $role])->assertRedirect();
        }
        $visitor->get('/sandbox/home')->assertOk();

        // The same id on both sides: what matters is that the sandbox row names no account at all.
        $sandboxRow = DB::table('sessions')->where('id', $visitor->cookies[Sandbox::SESSION_COOKIE])->sole();
        $this->assertNull($sandboxRow->user_id);
        $this->assertSame([$user->id], DB::table('sessions')->whereNotNull('user_id')->pluck('user_id')->unique()->map(intval(...))->values()->all());

        $live->post('/account/log-out-other-devices', ['other_devices_password' => self::PASSWORD])->assertRedirect();
        $this->assertDatabaseHas('sessions', ['id' => $sandboxRow->id]);
        $visitor->get('/sandbox/home')->assertOk();

        // Leaving the sandbox touches only its own session.
        $visitor->post('/sandbox/exit', ['confirmed' => Confirmations::EXIT_SANDBOX])->assertRedirect();
        $this->assertDatabaseMissing('sessions', ['id' => $sandboxRow->id]);
        $this->assertTrue($live->isSignedIn());
    }

    public function test_live_sessions_are_never_ended_from_inside_a_sandbox(): void
    {
        $this->setUpSandboxes();
        $user = $this->staff();
        $live = $this->logIn($user);
        $this->startSandbox();

        try {
            $this->insideSandbox(fn () => app(UserSessions::class)->endAll($user));
            $this->fail('It ran inside a sandbox.');
        } catch (LogicException) {
            $this->assertTrue($live->isSignedIn());
        }
    }
}
