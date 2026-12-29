<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\PasswordResetEmail;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\MerchantApplication;
use App\Models\User;
use App\Services\Districts\DistrictRules;
use App\Services\Districts\MerchantApplications;
use App\Services\Payments\StripeOnboarding;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\SendsEmail;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * Applications sent in 2026 are deleted on 2027-01-01, as promised. A shop
 * still setting up Stripe payouts then keeps its shop and login, and goes
 * live after Stripe and a person at Local Goods confirm it, with no
 * application left.
 */
class ShopFinishesAfterDeletionTest extends TestCase
{
    use FakesDcAddresses;
    use MakesApplications;
    use RefreshDatabase;
    use SendsEmail;
    use UsesFakeStripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 12:00');
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();
        $this->fakeStripe();
        $this->eligibilityReply();
    }

    /** A shop that signed in from its link and opened Stripe's form, but hasn't finished it. */
    private function shopSettingUp(string $email = 'owner@inbox.test'): Merchant
    {
        $application = $this->approved(['contact_email' => $email]);
        app(MerchantApplications::class)->startOnboarding($application);
        $merchant = $application->fresh()->merchant;
        app(StripeOnboarding::class)->link($merchant);

        return $merchant->fresh();
    }

    private function deleteAsPromised(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 03:35', 'America/New_York'));
        $this->artisan('applications:purge')->assertSuccessful();
        $this->assertSame(0, MerchantApplication::where('is_sample', false)->count(), 'The promised deletion still happens');
    }

    private function stripeConfirms(Merchant $merchant): void
    {
        $this->postWebhook($this->stripeEvent('account.updated', $this->stripe->completeOnboarding($merchant->stripe_account_id)))->assertOk();
    }

    public function test_the_shop_goes_live_after_its_application_was_deleted(): void
    {
        $merchant = $this->shopSettingUp();
        $this->deleteAsPromised();
        $employee = Employee::orderBy('id')->firstOrFail();

        $this->actingAs($merchant->user)->get('/merchant')->assertOk()->assertSee('Not live yet.');
        $this->assertFalse(DistrictRules::mayRedeem($employee, $merchant->fresh()));

        $this->stripeConfirms($merchant);
        $this->assertNull($merchant->fresh()->live_at, 'A person confirms it first (ADR 0058)');
        $admin = $this->staff(Role::PlatformAdmin);
        $this->actingAs($admin)->get(route('admin.shop-checks.show', $merchant))->assertOk()->assertSee('Deleted, as our Privacy page promises.');
        $this->confirmShop($merchant);

        $this->assertNotNull($merchant->fresh()->live_at);
        $this->assertTrue(DistrictRules::mayRedeem($employee, $merchant->fresh()));
        $this->actingAs(User::findOrFail($merchant->user_id))->get('/merchant')->assertOk()->assertDontSee('Not live yet.');
    }

    public function test_it_goes_live_once(): void
    {
        $merchant = $this->shopSettingUp();
        $this->deleteAsPromised();
        $this->stripeConfirms($merchant);
        $this->confirmShop($merchant);
        $live = $merchant->fresh()->live_at;

        $this->travel(1)->hours();
        $this->stripeConfirms($merchant);

        $this->assertEquals($live, $merchant->fresh()->live_at);
    }

    public function test_stripe_alone_never_makes_a_shop_live(): void
    {
        $merchant = $this->shopSettingUp();
        $this->deleteAsPromised();
        DB::table('merchants')->where('id', $merchant->id)->update(['district_approved_at' => null]);

        $this->stripeConfirms($merchant);

        $this->assertNull($merchant->fresh()->live_at, 'The BID\'s approval is still needed');
    }

    public function test_the_approval_alone_never_makes_a_shop_live(): void
    {
        $merchant = $this->shopSettingUp();
        $this->deleteAsPromised();

        $this->assertFalse(app(MerchantApplications::class)->waitForCheckIfReady($merchant));
        $this->assertNull($merchant->fresh()->live_at);
    }

    public function test_its_owner_can_still_sign_in_by_choosing_a_password(): void
    {
        $this->emailOn();
        $merchant = $this->shopSettingUp();
        $this->deleteAsPromised();

        $this->get('/apply/status')->assertOk()->assertSee('data-application-deleted-help', false)->assertSee('Forgot password?');
        $this->post('/forgot-password', ['email' => 'owner@inbox.test']);
        $link = '';
        Mail::assertSent(PasswordResetEmail::class, function (PasswordResetEmail $m) use (&$link) {
            $link = $m->link;

            return $m->hasTo('owner@inbox.test');
        });
        $password = 'a-brand-new-fake-password';
        $this->post(route('password.choose.store'), ['token' => substr($link, strpos($link, '#') + 1), 'email' => 'owner@inbox.test',
            'password' => $password, 'password_confirmation' => $password])->assertRedirect(route('login'));

        $this->post('/login', ['email' => 'owner@inbox.test', 'password' => $password]);
        $this->assertAuthenticatedAs(User::findOrFail($merchant->user_id));
        $this->post('/merchant/stripe/onboard')->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('error');
    }

    public function test_the_count_is_right_and_changes_nothing(): void
    {
        $this->shopSettingUp();
        $this->approved(['contact_email' => 'approved@inbox.test']);
        $this->apply(['contact_email' => 'waiting@inbox.test']);
        $before = DB::table('merchant_applications')->orderBy('id')->get()->toJson().DB::table('merchants')->orderBy('id')->get()->toJson();

        $this->artisan('applications:check-unfinished')
            ->expectsOutputToContain('December 31, 2026 (DC time), samples left out: 3.')
            ->expectsOutputToContain('still setting up Stripe payouts: 1.')
            ->expectsOutputToContain('approved but never signed in: 1.')
            ->expectsOutputToContain('still waiting for a decision: 1.')
            ->expectsOutputToContain('already deleted: 0.')
            ->doesntExpectOutputToContain('inbox.test')
            ->doesntExpectOutputToContain('Kettle')
            ->assertExitCode(0);

        $this->assertSame($before, DB::table('merchant_applications')->orderBy('id')->get()->toJson().DB::table('merchants')->orderBy('id')->get()->toJson());

        $this->deleteAsPromised();
        $this->artisan('applications:check-unfinished')->expectsOutputToContain('already deleted: 1.')->assertExitCode(0);
    }
}
