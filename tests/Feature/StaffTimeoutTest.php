<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Http\Middleware\EndStaffSessions;
use App\Http\Middleware\RequireTwoStepSignIn;
use App\Models\AdminAuditEvent;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\ReviewerLinks;
use App\Support\StaffTimeout;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\RealSessions;
use Tests\Support\AccessibilityAudit;
use Tests\Support\TestBrowser;
use Tests\TestCase;

/**
 * Staff are signed out after 30 minutes without activity and 12 hours after
 * signing in (ADR 0056), in real database sessions. What the page does with
 * it, the warning and the covered form, is tests/e2e/staff-timeout.spec.mjs.
 */
class StaffTimeoutTest extends TestCase
{
    use DuringJudging, RealSessions, RefreshDatabase;

    protected bool $staffTimeout = true;

    private const PASSWORD = 'fake-example-password-1';

    private const JSON = ['HTTP_ACCEPT' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useRealSessions();
    }

    /** A real sign-in: password, then a code. */
    private function staff(Role $role): TestBrowser
    {
        $user = User::factory()->role($role)->create(['password' => self::PASSWORD]);
        $this->giveMembership($user);
        $codes = ['fake-recovery-code-one', 'fake-recovery-code-two'];
        $user->forceFill(['two_factor_secret' => encrypt('NOTAREALKEYEXAMP'), 'two_factor_recovery_codes' => encrypt(json_encode($codes)), 'two_factor_confirmed_at' => now()])->save();
        $browser = $this->browserFor($user->email, self::PASSWORD);
        $browser->post('/two-factor-challenge', ['recovery_code' => $codes[0]])->assertRedirect(route('dashboard'));

        return $browser;
    }

    /** The shared demo login that opens the live demo's $role pages. */
    private function demoLogin(string $key, Role $role): TestBrowser
    {
        $user = User::factory()->role($role)->create(['email' => config("demo.accounts.$key.email"), 'password' => self::PASSWORD]);
        $this->giveMembership($user);

        return $this->browserFor($user->email, self::PASSWORD);
    }

    /** What the page's own timer asks. */
    private function timer(TestBrowser $browser): array
    {
        return $browser->request('GET', route('staff-session.show'))->assertOk()->json();
    }

    public static function staffPages(): array
    {
        return ['platform admin' => [Role::PlatformAdmin, '/admin'], 'BID admin' => [Role::BidAdmin, '/bid-admin'], 'HR admin' => [Role::EmployerAdmin, '/employer']];
    }

    public function test_the_times_are_thirty_minutes_and_twelve_hours_and_no_setting_changes_them(): void
    {
        $this->assertSame([30, 12, 120], array_values(config('staff_session')));
        $this->assertStringNotContainsString('env(', file_get_contents(config_path('staff_session.php')));
    }

    #[DataProvider('staffPages')]
    public function test_thirty_minutes_without_activity_signs_out(Role $role, string $page): void
    {
        $browser = $this->staff($role);
        $browser->get($page)->assertOk();
        $this->travel(29)->minutes();
        $browser->get($page)->assertOk();   // opening a page starts the 30 minutes again
        $this->travel(29)->minutes();
        $browser->get($page)->assertOk()->assertSee('data-staff-session', false);

        $this->travel(31)->minutes();
        $browser->get($page)->assertRedirect(route('login'));
        $browser->get('/login')->assertOk()->assertSee('You were logged out after 30 minutes without activity')->assertDontSee(RequireTwoStepSignIn::NOTHING_SENT);
        $browser->get($page)->assertRedirect(route('login'));
        $this->assertSame([['how' => 'no-activity']], AdminAuditEvent::where('action', AuditAction::SignedOut)->get()->pluck('details')->all());
    }

    #[DataProvider('staffPages')]
    public function test_twelve_hours_after_signing_in_it_ends_however_active(Role $role, string $page): void
    {
        $browser = $this->staff($role);
        for ($i = 1; $i <= 35; $i++) {   // to 11 hours 40 minutes
            $this->travel(20)->minutes();
            $browser->get($page)->assertOk();
        }
        $left = $this->timer($browser);
        $this->assertEqualsWithDelta(20 * 60, $left['max'], 30);
        $this->travel(21)->minutes();
        $browser->get($page)->assertRedirect(route('login'));
        $browser->get('/login')->assertSee('it has been 12 hours since you logged in');
        $this->assertSame([['how' => '12-hour-limit']], AdminAuditEvent::where('action', AuditAction::SignedOut)->get()->pluck('details')->all());
    }

    /** With JavaScript off there is no warning: the form comes too late, does nothing, and the page says so. */
    public function test_a_form_sent_too_late_changes_nothing_and_says_so(): void
    {
        $browser = $this->staff(Role::EmployerAdmin);
        $browser->get('/employer')->assertOk();
        $before = \DB::table('employees')->count();
        $this->travel(31)->minutes();

        $browser->post(route('employer.roster.store'), ['display_name' => 'Wren Okafor'])->assertRedirect(route('login'));
        $browser->get('/login')->assertOk()->assertSee('You were logged out after 30 minutes without activity')->assertSee(RequireTwoStepSignIn::NOTHING_SENT);
        $this->assertSame($before, \DB::table('employees')->count());
    }

    public function test_background_questions_are_not_activity_and_typing_is(): void
    {
        $browser = $this->staff(Role::PlatformAdmin);
        $browser->get('/admin')->assertOk();
        $this->travel(20)->minutes();
        $status = $this->timer($browser);
        $this->assertTrue($status['signed_in']);
        $this->assertEqualsWithDelta(600, $status['idle'], 5);

        $browser->post(route('staff-session.stay'))->assertOk()->assertJson(['signed_in' => true]);
        $this->assertEqualsWithDelta(1800, $this->timer($browser)['idle'], 5);

        $this->travel(31)->minutes();
        $this->assertSame(['signed_in' => false], $this->timer($browser));
        $this->assertSame(['signed_in' => false], $this->timer($browser), 'And it really is signed out');
        $browser->get('/admin')->assertRedirect(route('login'));
    }

    /** The covered page opens again only for the same person acting for the same organization. */
    public function test_a_page_knows_who_opened_it(): void
    {
        $admin = $this->staff(Role::PlatformAdmin);
        $who = $this->timer($admin)['who'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $who);
        $this->assertStringContainsString('data-who="'.$who.'"', $admin->get('/admin')->getContent());
        $this->assertNotSame($who, $this->timer($this->staff(Role::BidAdmin))['who']);

        $user = User::factory()->role(Role::EmployerAdmin)->create();
        $first = OrganizationMembership::ensure($user, Role::EmployerAdmin, Employer::orderBy('id')->first());
        $other = OrganizationMembership::ensure($user, Role::PlatformAdmin, null);
        $codes = [];
        foreach ([$first, $other] as $membership) {
            $this->actingAs($user)->withSession(['membership_id' => $membership->id]);
            $codes[] = $this->getJson(route('staff-session.show'))->json('who');
        }
        $this->assertNotSame($codes[0], $codes[1]);
    }

    // The live demo

    /** Someone reading the BID or employer demo, with a page opened or a scroll now and then, for three hours. */
    #[DataProvider('demoStaff')]
    public function test_reading_the_live_demo_never_signs_out_and_leaving_it_is_friendly(string $key, Role $role, string $page): void
    {
        $browser = $this->demoLogin($key, $role);
        for ($i = 0; $i < 9; $i++) {
            $browser->get($page)->assertOk();
            $this->travel(10)->minutes();
            $browser->post(route('staff-session.stay'))->assertOk()->assertJson(['signed_in' => true]);   // scrolling
            $this->travel(10)->minutes();
        }
        $browser->get($page)->assertOk();

        $this->travel(31)->minutes();
        $browser->get($page)->assertRedirect(route('login'));
        $browser->get('/login')->assertOk()->assertSee('You were logged out after 30 minutes without activity, to keep the account safe. Log in again to carry on.');
        $browser->post('/login', ['email' => config("demo.accounts.$key.email"), 'password' => self::PASSWORD])->assertRedirect(url($page));   // back to where they were
        $browser->get($page)->assertOk();
    }

    public static function demoStaff(): array
    {
        return ['BID admin' => ['bid_admin', Role::BidAdmin, '/bid-admin'], 'employer' => ['employer_admin', Role::EmployerAdmin, '/employer']];
    }

    #[DataProvider('demoStaff')]
    public function test_keep_me_logged_in_does_not_start_another_twelve_hours(string $key, Role $role, string $page): void
    {
        $user = User::factory()->role($role)->create(['email' => config("demo.accounts.$key.email"), 'password' => self::PASSWORD]);
        $this->giveMembership($user);
        $cookie = $this->rememberCookieOnly($this->browserFor($user->email, self::PASSWORD, remember: true));

        $cookie->get($page)->assertRedirect(route('login'));
        $cookie->get('/login')->assertSee(EndStaffSessions::NOT_KEPT);
        $cookie->get($page)->assertRedirect(route('login'));
    }

    // Everyone else

    public function test_employees_merchants_and_judges_are_not_signed_out(): void
    {
        foreach ([[Role::Employee, '/employee'], [Role::Merchant, '/merchant'], [Role::Judge, '/judge']] as [$role, $page]) {
            $this->signIn($role);
            $this->get($page)->assertOk()->assertDontSee('data-staff-session', false);
            $this->travel(100)->minutes();
            $this->get($page)->assertOk();
            $this->travel(13)->hours();
            $this->get($page)->assertOk();
            Auth::logout();
            $this->flushSession();
        }
    }

    public function test_a_judge_looking_at_staff_pages_has_no_timer_and_cannot_use_it(): void
    {
        $judge = User::factory()->role(Role::Judge)->create();
        app(ReviewerLinks::class)->newLink($judge);
        $this->actingAs($judge)->get('/bid-admin')->assertOk()->assertDontSee('data-staff-session', false);
        $this->post(route('staff-session.stay'))->assertForbidden();
        $this->getJson(route('staff-session.show'))->assertExactJson(['signed_in' => false]);
    }

    public function test_a_session_from_before_this_rule_starts_its_times_now(): void
    {
        $this->freezeSecond(); // the page and this line must read the same second
        $user = $this->signIn(Role::PlatformAdmin);
        $this->get('/admin')->assertOk()->assertSessionHas(StaffTimeout::SIGNED_IN, now()->getTimestamp());
        $this->travel(31)->minutes();
        $this->get('/admin')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNotNull($user->fresh());
    }

    // The page

    public function test_every_staff_page_has_the_warning_and_the_cover_and_public_pages_only_count_reading(): void
    {
        $this->signIn(Role::BidAdmin);
        $html = $this->get('/bid-admin')->assertOk()->assertSee('data-staff-warning', false)->assertSee('What you typed on this page is still here')->getContent();
        $this->assertSame([], AccessibilityAudit::problems($html));
        $this->get('/')->assertOk()->assertSee('data-quiet', false)->assertDontSee('data-staff-cover', false);
        $this->get('/account/two-step-sign-in');
        $this->get('/user/confirm-password')->assertOk()->assertSee('data-staff-cover', false);
        Auth::logout();
        $this->flushSession();
        $this->get('/login')->assertOk()->assertDontSee('data-staff-session', false)->assertSee('Staff accounts log in each time');
    }
}
