<?php

namespace Tests\Feature;

use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Http\Middleware\RequireTwoStepSignIn;
use App\Models\District;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations\InvitationNotValid;
use App\Services\Invitations\Invitations;
use App\Services\ReviewerLinks;
use App\Services\Sandbox\Sandbox;
use App\Support\CurrentOrganization;
use App\Support\RequiredTwoStep;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\MakesInvitations;
use Tests\Concerns\RealSessions;
use Tests\Concerns\UsesSandboxes;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/**
 * Staff can't use the site without two-step sign-in and a code given in this
 * session, whichever way they signed in; and shared demo logins, judge links
 * and sandboxes, which have no code, never open a real staff account (ADR 0056).
 */
class RequiredTwoStepTest extends TestCase
{
    use DuringJudging, MakesInvitations, RealSessions, RefreshDatabase, UsesSandboxes;

    private const PASSWORD = 'fake-example-password-1';

    /** Everything in app/ that signs someone in, besides Fortify's own login and code pages. A new one fails the scan below. */
    private const SIGN_IN_CALLS = [
        'Http/Controllers/Districts/ApplyController.php' => 'a merchant applicant, from their status link',
        'Http/Controllers/InvitationAcceptController.php' => 'someone who just made an account from an invite',
        'Http/Controllers/JudgeLinkController.php' => 'a reviewer, from their magic link',
        'Http/Controllers/SandboxController.php' => 'a fictional person inside a sandbox',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function staff(Role $role, bool $twoStep = true): User
    {
        $user = User::factory()->role($role)->create(['password' => self::PASSWORD]);
        if ($twoStep) {
            $user->forceFill(['two_factor_secret' => encrypt('NOTAREALKEYEXAMP'), 'two_factor_recovery_codes' => encrypt('["fake-recovery-code-one"]'), 'two_factor_confirmed_at' => now()])->save();
        }

        return $user;
    }

    public static function staffRoles(): array
    {
        return ['platform admin' => [Role::PlatformAdmin, '/admin'], 'BID admin' => [Role::BidAdmin, '/bid-admin'], 'HR admin' => [Role::EmployerAdmin, '/employer']];
    }

    // Every way of signing in

    #[DataProvider('staffRoles')]
    public function test_a_password_alone_opens_nothing_and_a_code_does(Role $role, string $page): void
    {
        $user = $this->staff($role);
        $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
        $this->get($page)->assertRedirect(route('login'));
        $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD]);
        $this->post('/two-factor-challenge', ['recovery_code' => 'fake-recovery-code-one'])->assertRedirect($page);   // where they were going
        $this->get($page)->assertOk();
    }

    /** Stands for the "Keep me logged in" cookie, a status link, a session from before this rule, and any way added later. */
    #[DataProvider('staffRoles')]
    public function test_signed_in_any_other_way_without_a_code_is_signed_out(Role $role, string $page): void
    {
        $user = $this->staff($role);
        foreach ([[], [RequiredTwoStep::SESSION_KEY => $user->id + 1], [RequiredTwoStep::SESSION_KEY => (string) $user->id]] as $session) {
            Auth::guard('web')->login($user, remember: true);
            $this->withSession($session)->get($page)->assertRedirect(route('login'))->assertSessionHas('notice', RequireTwoStepSignIn::SIGN_IN_AGAIN);
            $this->assertGuest();
        }
        Auth::guard('web')->login($user);
        $this->post('/feedback')->assertRedirect(route('login'))->assertSessionHas('notice', RequireTwoStepSignIn::SIGN_IN_AGAIN.' Nothing was sent or saved.');
        $this->get('/login')->assertSee('Staff accounts enter a code each time they log in.');
        Auth::guard('web')->login($user);
        $this->getJson($page)->assertUnauthorized();
    }

    public function test_no_other_code_in_the_app_signs_anyone_in(): void
    {
        $found = [];
        foreach (File::allFiles(app_path()) as $file) {
            if (preg_match('/(Auth::|auth\(\)->)(guard\([^;]*\)->)?(login|attempt|setUser|once)\(|loginUsingId|onceUsingId|StatefulGuard|SessionGuard;/', $file->getContents()) === 1) {
                $found[] = $file->getRelativePathname();
            }
        }
        sort($found);
        $this->assertSame(array_keys(self::SIGN_IN_CALLS), $found);
        $this->assertFalse(Features::enabled('passkeys'), 'Passkeys would be another way in: decide what RequiredTwoStep does with them first');
    }

    public function test_only_a_correct_code_marks_a_session(): void
    {
        $writers = collect(File::allFiles(app_path()))->filter(fn ($f) => str_contains($f->getContents(), 'markGiven(') || str_contains($f->getContents(), 'two_step_given_by'))
            ->map(fn ($f) => $f->getRelativePathname())->sort()->values()->all();
        $this->assertSame(['Providers/AppServiceProvider.php', 'Support/RequiredTwoStep.php'], $writers);
    }

    public function test_every_role_a_login_holds_counts_not_just_the_one_in_use(): void
    {
        $user = User::factory()->role(Role::Merchant)->create();
        $shop = Merchant::whereNull('user_id')->orderBy('id')->firstOrFail();
        $shop->update(['user_id' => $user->id]);
        $merchant = OrganizationMembership::ensure($user, Role::Merchant, $shop);
        $this->actingAsWithoutTwoStep($user)->get('/merchant')->assertOk();

        $staff = OrganizationMembership::ensure($user, Role::BidAdmin, CurrentOrganization::demoDistrict());
        $this->withSession([CurrentOrganization::SESSION_KEY => $merchant->id])->get('/merchant')->assertRedirect(route('account.two-step'));
        $staff->forceFill(['revoked_at' => now()])->save();
        $this->get('/merchant')->assertOk();
    }

    // Before it is set up

    #[DataProvider('staffRoles')]
    public function test_staff_without_it_go_from_the_password_to_the_setup_page_and_finish_there(Role $role, string $page): void
    {
        $user = $this->staff($role, twoStep: false);
        $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertRedirect(route('account.two-step'));
        $html = $this->get('/account/two-step-sign-in')->assertOk()->assertSee('Three steps, about two minutes')->assertSee('Set up two-step sign-in first.')->getContent();
        $this->assertSame([], AccessibilityAudit::problems($html));

        $this->post('/user/two-factor-authentication');
        $html = $this->get('/account/two-step-sign-in')->assertOk()->assertSee('Enter the code the app shows')->getContent();
        $this->assertSame([], AccessibilityAudit::problems($html));
        $this->from('/account/two-step-sign-in')->post('/user/confirmed-two-factor-authentication', ['code' => '000000'])->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', 'code');
        $this->get($page)->assertRedirect(route('account.two-step'));

        $code = (new Google2FA)->getCurrentOtp(decrypt($user->fresh()->two_factor_secret));
        $this->from('/account/two-step-sign-in')->post('/user/confirmed-two-factor-authentication', ['code' => $code])->assertRedirect('/account/two-step-sign-in');
        $this->get('/account/two-step-sign-in')->assertSee('Your recovery codes')->assertSee('I have saved these codes');
        $this->get($page)->assertOk();
    }

    public function test_before_setup_nothing_else_opens_and_no_form_changes_anything(): void
    {
        $user = $this->staff(Role::PlatformAdmin, twoStep: false);
        $outside = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            /** @var LaravelRoute $route */
            if (! in_array('web', $route->gatherMiddleware(), true)) {
                $outside[] = $route->uri();

                continue;
            }
            if (in_array($route->getName(), RequireTwoStepSignIn::OPEN_ROUTES, true) || str_starts_with($route->uri(), 'sandbox')) {
                continue;
            }
            $uri = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
            $writes = [];
            $method = collect($route->methods())->first(fn ($m) => ! in_array($m, ['HEAD', 'OPTIONS'], true));
            $this->actingAsWithoutTwoStep($user);
            DB::listen(function ($q) use (&$writes) {
                preg_match('/^\s*(insert|update|delete)/i', $q->sql) && $writes[] = $q->sql;
            });
            $response = $this->call($method, $uri);
            $this->assertTrue($response->isRedirect(route('account.two-step')) || $response->getStatusCode() === 404, "$method $uri: ".$response->getStatusCode());
            $this->assertSame([], $writes, "$method $uri wrote something");
        }
        sort($outside);
        $this->assertSame(['health', 'stripe/webhook', 'up'], $outside, 'Outside the web group: no session, so no one is signed in there');
        foreach (['faq', 'privacy', 'terms', 'contact'] as $open) {
            $this->get(route($open))->assertOk();
        }
        $this->postJson(route('admin.payment-limits.store'))->assertForbidden()->assertJson(['message' => 'Set up two-step sign-in first. Nothing was sent or saved.']);
        $this->post('/logout');
        $this->assertGuest();
    }

    public function test_new_staff_land_on_setup_straight_after_an_invite(): void
    {
        $made = $this->makeInvite($this->hrAdmin(), Role::EmployerAdmin, 'new.hr@inbox.test');
        auth()->logout();
        $this->flushSession();
        $this->openInvite($made['key']);
        $this->post(route('invite.accept'), ['name' => 'New Person', 'email' => 'new.hr@inbox.test', 'password' => self::PASSWORD.'-Long1', 'password_confirmation' => self::PASSWORD.'-Long1'])->assertRedirect(route('employer.dashboard'));
        $this->get('/employer')->assertRedirect(route('account.two-step'));
        $this->get('/account/two-step-sign-in')->assertOk()->assertSee('Welcome. You now have access');
    }

    // Moving to a new phone

    public function test_staff_cannot_turn_it_off_or_swap_the_key_without_a_code(): void
    {
        $user = $this->staff(Role::PlatformAdmin);
        $key = $user->two_factor_secret;
        $this->actingAs($user);
        $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);   // a password given a moment ago isn't enough
        foreach ([[], ['move_password' => 'wrong-example']] as $data) {
            $this->delete('/user/two-factor-authentication', ['move_code' => 'fake-recovery-code-one'] + $data)->assertSessionHasErrorsIn('moveTwoStep', 'move_password');
        }

        foreach ([[], ['confirmed' => 'turn-off-two-step'], ['move_code' => ['x']], ['move_code' => 'fake-guess'], ['move_code' => '123456']] as $data) {
            $this->delete('/user/two-factor-authentication', ['move_password' => self::PASSWORD] + $data)->assertSessionHasErrorsIn('moveTwoStep', 'move_code');
        }
        $this->delete('/user/two-factor-authentication', ['move_password' => self::PASSWORD, 'move_code' => 'fake-recovery-code-one'])->assertSessionHasErrorsIn('moveTwoStep', 'move_code');
        $this->assertSame('Too many tries. Wait a minute, then try again.', session('errors')->getBag('moveTwoStep')->first('move_code'));
        $this->post('/user/two-factor-authentication', ['force' => '1'])->assertSessionHas('error');
        $this->assertSame($key, $user->fresh()->two_factor_secret);

        $this->travel(61)->seconds();
        $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $this->assertSame([], AccessibilityAudit::problems($this->get('/account/two-step-sign-in')->assertOk()->getContent()));
        $this->delete('/user/two-factor-authentication', ['move_password' => self::PASSWORD, 'move_code' => 'fake-recovery-code-one'])->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->two_factor_secret);
        $this->get('/admin')->assertRedirect(route('account.two-step'));
    }

    // Shared demo logins

    public function test_shared_demo_logins_open_the_demo_without_a_code(): void
    {
        foreach (['bid_admin' => [Role::BidAdmin, '/bid-admin'], 'employer_admin' => [Role::EmployerAdmin, '/employer']] as $key => [$role, $page]) {
            $user = User::factory()->role($role)->create(['email' => config("demo.accounts.$key.email"), 'password' => self::PASSWORD]);
            $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertRedirect('/dashboard');
            $this->get($page)->assertOk();
            $this->get('/admin')->assertForbidden();
            $this->post('/logout');
        }
    }

    public function test_a_shared_demo_login_given_real_access_is_refused_and_signed_out(): void
    {
        $user = User::factory()->role(Role::BidAdmin)->create(['email' => config('demo.accounts.bid_admin.email')]);
        $this->actingAsWithoutTwoStep($user)->get('/bid-admin')->assertOk();
        $copy = (array) DB::table('districts')->orderBy('id')->first();
        unset($copy['id']);
        $real = District::findOrFail(DB::table('districts')->insertGetId(['name' => 'Real Example District', 'slug' => 'real-example', 'is_demo' => false] + $copy));

        foreach ([[Role::BidAdmin, $real], [Role::PlatformAdmin, null]] as [$role, $organization]) {
            $given = OrganizationMembership::ensure($user, $role, $organization);
            foreach (['/bid-admin', '/admin', '/account', '/account/two-step-sign-in'] as $page) {
                $this->actingAsWithoutTwoStep($user)->get($page)->assertForbidden()->assertSee('This login can\'t be used here');
                $this->assertGuest();
            }
            $given->forceFill(['revoked_at' => now()])->save();
        }
        $this->actingAsWithoutTwoStep($user)->get('/bid-admin')->assertOk();
    }

    public function test_a_shared_demo_login_cannot_accept_an_invite_to_a_real_organization(): void
    {
        $made = $this->makeInvite($this->hrAdmin(), Role::EmployerAdmin, 'someone@inbox.test');
        $user = User::factory()->role(Role::EmployerAdmin)->create(['email' => config('demo.accounts.employer_admin.email')]);
        $employer = Employer::orderBy('id')->firstOrFail();
        DB::table('invitations')->where('id', $made['invitation']->id)->update(['email' => $user->email]);
        DB::table('employers')->where('id', $employer->id)->update(['is_demo' => false]);

        try {
            app(Invitations::class)->accept($made['invitation']->fresh(), $user);
            $this->fail('Accepted.');
        } catch (InvitationNotValid) {
            $this->assertNull($made['invitation']->fresh()->accepted_at, 'Nothing was used up');
        }
    }

    // Judge links

    public function test_a_judge_link_only_ever_opens_a_read_only_reviewer(): void
    {
        $links = app(ReviewerLinks::class);
        [$judge, $link] = $links->invite('Casey Example', 'casey.judge@inbox.test', ReviewerType::ContestJudge);
        $token = explode('.', explode('#', $link)[1], 2)[1];
        $staff = $this->staff(Role::PlatformAdmin);

        // The same token against a staff account, even one that somehow had it stored.
        $this->post('/judge-access', ['link' => $staff->id.'.'.$token]);
        $this->assertGuest();
        $staff->forceFill(['invite_token_hash' => $judge->fresh()->invite_token_hash])->save();
        $this->post('/judge-access', ['link' => $staff->id.'.'.$token]);
        $this->assertGuest();

        $this->post('/judge-access', ['link' => $judge->id.'.'.$token])->assertRedirect('/judge');
        $this->get('/judge')->assertOk();
        $this->get('/admin')->assertForbidden();
        $this->post(route('employer.purchases.store'))->assertForbidden();

        // A reviewer given staff access by mistake is refused, not let in.
        DB::table('organization_memberships')->insert(['user_id' => $judge->id, 'organization_type' => 'platform', 'role' => 'platform_admin', 'created_at' => now(), 'updated_at' => now()]);
        $this->get('/judge')->assertForbidden()->assertSee('This login can\'t be used here');
        $this->assertGuest();
    }

    // Sandboxes

    public function test_a_sandbox_never_opens_a_live_staff_account(): void
    {
        $this->setUpSandboxes();
        $this->useRealSessions();
        $admin = $this->staff(Role::PlatformAdmin);
        $before = DB::table('users')->orderBy('id')->get()->toArray();

        $visitor = $this->browser();
        $visitor->post('/sandbox/start')->assertRedirect(route('sandbox.home'));
        foreach (['bid_admin' => '/bid-admin', 'employer' => '/employer', 'reviewer' => '/bid-admin'] as $role => $page) {
            $visitor->post('/sandbox/role', ['role' => $role])->assertRedirect();
            $visitor->get($page)->assertOk();   // the fictional copy, with no code
        }
        foreach (['/admin', '/admin/accounts', '/admin/audit-log', '/account', '/account/two-step-sign-in', '/login', '/two-factor-challenge'] as $page) {
            $visitor->get($page)->assertNotFound();
        }
        $visitor->post('/sandbox/role', ['role' => 'platform_admin']);
        $visitor->get('/admin')->assertNotFound();

        // Its session, carried to the live site without the sandbox, is nobody.
        $live = $this->browser();
        $live->cookies = [config('session.cookie') => $visitor->cookies[Sandbox::SESSION_COOKIE]];
        $live->get('/admin')->assertRedirect(route('login'));
        $live->get('/bid-admin')->assertRedirect(route('login'));

        // And a live session carried into a sandbox opens only the sandbox.
        $real = $this->browserFor($admin->email, self::PASSWORD);
        $real->post('/two-factor-challenge', ['recovery_code' => 'fake-recovery-code-one'])->assertSessionHasNoErrors();
        $real->get('/admin')->assertOk();
        $mixed = $visitor->copy();
        $mixed->cookies += $real->cookies;
        $mixed->get('/admin')->assertNotFound();
        $changed = array_diff_key((array) DB::table('users')->find($admin->id), array_flip(['last_seen_at', 'updated_at', 'two_factor_recovery_codes', 'first_login_at', 'previous_login_at', 'last_login_at', 'remember_token']));
        $this->assertSame(array_intersect_key((array) collect($before)->firstWhere('id', $admin->id), $changed), $changed);
    }
}
