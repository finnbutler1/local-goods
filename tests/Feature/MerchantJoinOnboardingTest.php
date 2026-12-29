<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Controllers\Districts\ApplyController;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantApplication;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\Districts\MerchantApplications;
use App\Services\RedemptionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Joining end to end (ADR 0031), with fake Stripe and a fake address
 * service: apply → check → approve → sign in from the status link →
 * Stripe Express onboarding → live → employees can spend credits there.
 */
class MerchantJoinOnboardingTest extends TestCase
{
    use FakesDcAddresses;
    use MakesApplications;
    use RefreshDatabase;
    use UsesFakeStripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();
        $this->fakeStripe();
    }

    public function test_a_shop_goes_from_applying_to_taking_credits(): void
    {
        // 1. Apply, and keep the link shown once.
        $html = $this->post('/apply', [...$this->applicationData(), 'prototype' => '1'])->assertOk()->getContent();
        preg_match('#/apply/status\#(\d+\.[A-Za-z0-9]{40})"#', $html, $m);
        $key = $m[1];
        $application = MerchantApplication::where('is_sample', false)->sole();

        // 2–3. The BID admin checks and approves.
        $this->eligibilityReply();
        $this->signIn(Role::BidAdmin);
        $this->post("/bid-admin/applications/{$application->id}/check");
        $this->post("/bid-admin/applications/{$application->id}/approve", ['reason' => 'Independent, inside the district.', ...$this->checklistFields($application)]);
        $this->assertSame(MerchantApplication::BID_APPROVED, $application->fresh()->status);
        auth()->logout();

        // The shop isn't in any wallet yet.
        $this->assertNotContains('Kettle & Crumb', $this->walletShops());

        // 4. The applicant opens the link and signs in.
        $this->post('/apply/status', ['link' => $key])->assertRedirect('/apply/status');
        $this->get('/apply/status')->assertSee('Step 4 of 5: approved. Set up payouts with Stripe.')->assertSee('Sign in and set up payouts');
        $this->post('/apply/status/sign-in')->assertRedirect('/merchant');

        $user = User::where('email', 'owner@example.com')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->memberships()->where('role', Role::Merchant->value)->exists());
        $this->get('/merchant')->assertOk()->assertSee(ApplyController::PROTOTYPE_NOTICE)->assertSee('Not live yet.');

        // Stripe Express onboarding (test mode), the existing flow.
        $this->post('/merchant/stripe/onboard')->assertRedirect();
        $merchant = $application->fresh()->merchant;
        $this->assertNotNull($merchant->stripe_account_id);
        $this->assertNull($merchant->live_at);

        // 5. Stripe says the account can receive transfers, and a person at Local Goods confirms the shop: live.
        $this->postWebhook($this->stripeEvent('account.updated', $this->stripe->completeOnboarding($merchant->stripe_account_id)))->assertOk();

        $this->assertNull($merchant->fresh()->live_at);
        $this->assertNotContains('Kettle & Crumb', $this->walletShops());
        $this->actingAs(User::findOrFail($user->id))->get('/merchant')->assertSee('data-shop-being-checked', false)->assertSee('Not live yet.');
        $this->confirmShop($merchant);

        $this->assertSame(MerchantApplication::LIVE, $application->fresh()->status);
        $this->assertNotNull($merchant->fresh()->live_at);
        $this->actingAs(User::findOrFail($user->id))->get('/merchant')->assertDontSee('Not live yet.')->assertDontSee('data-shop-being-checked', false);
        $this->assertContains('Kettle & Crumb', $this->walletShops());

        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(5, 'clear'));
        $redemption = app(RedemptionService::class)->redeem(Employee::orderBy('id')->firstOrFail(), $merchant->fresh(), 500);
        $this->assertTrue($redemption->isApproved());
    }

    /** @return array{0: MerchantApplication, 1: User} an application at step 4, its login signed in once from the link and out again */
    private function onboardingApplication(): array
    {
        $this->eligibilityReply();
        [$application, $token] = $this->apply();
        $applications = app(MerchantApplications::class);
        $checked = $applications->runCheck($application, $this->staff());
        $applications->approve($checked, $this->staff(), 'Independent, inside the district.', $this->reviewed($checked));
        $this->post('/apply/status', ['link' => $application->id.'.'.$token]);
        $this->post('/apply/status/sign-in')->assertRedirect('/merchant');
        $user = $application->fresh()->user;
        auth()->logout();

        return [$application->fresh(), $user];
    }

    public function test_the_status_link_carries_on_for_a_login_that_only_runs_this_shop(): void
    {
        [, $user] = $this->onboardingApplication();

        $this->post('/apply/status/sign-in')->assertRedirect('/merchant');
        $this->assertAuthenticatedAs($user);
    }

    public static function loginsThatNeedTheirPassword(): array
    {
        return [
            'also an HR admin' => [fn (User $user) => OrganizationMembership::ensure($user, Role::EmployerAdmin, Employer::orderBy('id')->first())],
            'also a BID admin' => [fn (User $user) => OrganizationMembership::ensure($user, Role::BidAdmin, District::default())],
            'also a platform admin' => [fn (User $user) => OrganizationMembership::ensure($user, Role::PlatformAdmin, null)],
            'two-step sign-in is on' => [fn (User $user) => $user->forceFill(['two_factor_secret' => encrypt('fake-example'), 'two_factor_confirmed_at' => now()])->save()],
            'no access left' => [fn (User $user) => $user->memberships()->update(['revoked_at' => now()])],
        ];
    }

    #[DataProvider('loginsThatNeedTheirPassword')]
    public function test_the_status_link_never_signs_in_a_login_with_anything_more(callable $change): void
    {
        [, $user] = $this->onboardingApplication();
        $change($user);

        $this->post('/apply/status/sign-in')->assertRedirect('/apply/status')->assertSessionHas('error', MerchantApplications::SIGN_IN_WITH_PASSWORD);
        $this->assertGuest();
    }

    /** @return list<string> */
    private function walletShops(): array
    {
        return Merchant::redeemableFor(Employee::orderBy('id')->firstOrFail())->pluck('name')->all();
    }
}
