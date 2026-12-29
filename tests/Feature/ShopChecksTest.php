<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Merchant;
use App\Models\MerchantApplication;
use App\Models\MerchantPayout;
use App\Models\MerchantStatusChange;
use App\Models\User;
use App\Services\Districts\MerchantApplications;
use App\Services\Districts\ShopConfirmations;
use App\Services\Payments\MerchantPayouts;
use App\Services\Payments\PayAgain;
use App\Services\Payments\StripeOnboarding;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SetsPaymentLimits;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * A person at Local Goods confirms each shop (ADR 0058): a new one isn't live
 * before that, and one that changed is sent nothing before that. The money
 * stays owed, and confirming sends it once.
 */
class ShopChecksTest extends TestCase
{
    use FakesDcAddresses;
    use MakesApplications;
    use MakesCorrections;
    use MakesDashboardRefunds;
    use MakesStripeChanges;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use SetsPaymentLimits;
    use UsesFakeStripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->highPaymentLimits();
        $this->withoutSeededCorrections();
        $this->fakeStripe();
        $this->fakeDcAddresses();
        $this->eligibilityReply();
    }

    /** Approved, and Stripe can pay it. */
    private function waitingShop(): Merchant
    {
        $application = $this->approved();
        app(MerchantApplications::class)->startOnboarding($application);
        $merchant = $application->fresh()->merchant;
        app(StripeOnboarding::class)->link($merchant);
        $this->postWebhook($this->stripeEvent('account.updated', $this->stripe->completeOnboarding($merchant->fresh()->stripe_account_id)))->assertOk();

        return $merchant->fresh();
    }

    /** What the page's form sends. @return array<string, string> */
    private function form(Merchant $merchant, array $overrides = []): array
    {
        return ['reason' => 'Stripe shows the same legal name.', 'shown' => ShopConfirmations::shown($merchant->fresh()), 'compared' => '1', ...$overrides];
    }

    public function test_the_page_shows_what_to_compare_and_where(): void
    {
        $shop = $this->waitingShop();
        $this->assertNull($shop->live_at);
        $this->signIn(Role::PlatformAdmin);

        $this->get(route('admin.shop-checks'))->assertOk()->assertSee('Kettle &amp; Crumb', false)->assertSee('New shop, not live yet.');
        $this->get(route('admin.shop-checks.show', $shop))->assertOk()
            ->assertSeeInOrder(['Legal name', 'Kettle &amp; Crumb LLC', 'Trading name', 'Address', '1700 K', 'License number', '400399990001'], false)
            ->assertSee('data-licence-result', false)
            ->assertSee('Connected accounts')->assertSee($shop->stripe_account_id)
            ->assertSee('prove nothing: Local Goods filled them in', false)
            ->assertSee('not the number on the form');
    }

    public function test_confirming_needs_the_tick_a_reason_and_the_password_and_makes_it_live_once(): void
    {
        $shop = $this->waitingShop();
        $admin = $this->signIn(Role::PlatformAdmin);
        $url = route('admin.shop-checks.confirm', $shop);

        $this->post($url, $this->form($shop, ['compared' => null]))->assertSessionHasErrors('compared', null, 'confirm');
        $this->post($url, $this->form($shop, ['reason' => 'ok']))->assertSessionHasErrors('reason', null, 'confirm');
        $this->assertNull($shop->fresh()->live_at);

        $this->post($url, $this->form($shop, ['confirmed' => Confirmations::CONFIRM_SHOP]))->assertSessionHas('status', $shop->name.' is confirmed. It is live: employees can spend credits there.');
        $live = $shop->fresh();
        $this->assertNotNull($live->live_at);
        $this->assertNotNull($live->confirmed_at);
        $this->assertNull($live->confirmation_needed_at);
        $this->assertSame(MerchantApplication::LIVE, MerchantApplication::where('merchant_id', $shop->id)->sole()->status);

        $this->post($url, $this->form($shop, ['confirmed' => Confirmations::CONFIRM_SHOP]))->assertSessionHas('status');
        $this->assertSame([MerchantStatusChange::WAITING, MerchantStatusChange::CONFIRMED], MerchantStatusChange::where('merchant_id', $shop->id)->orderBy('id')->pluck('action')->all());
        $this->assertSame($admin->id, MerchantStatusChange::latest('id')->first()->changed_by_user_id);
    }

    public function test_without_the_password_nothing_changes(): void
    {
        $shop = $this->waitingShop();
        $this->signIn(Role::PlatformAdmin);

        $this->post(route('admin.shop-checks.confirm', $shop), $this->form($shop))->assertOk()->assertSee('data-confirm-page', false)->assertSee('type="password"', false);
        $this->assertNull($shop->fresh()->live_at);
    }

    public function test_a_shop_that_changed_after_the_page_was_opened_is_refused(): void
    {
        $shop = $this->waitingShop();
        $form = $this->form($shop);
        $shop->forceFill(['legal_name' => 'Another Example LLC'])->save();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(ShopConfirmations::CHANGED);
        app(ShopConfirmations::class)->confirm($shop, $this->staff(Role::PlatformAdmin), $form['reason'], $form['shown']);
    }

    public function test_a_shop_stripe_cant_pay_is_refused(): void
    {
        $shop = $this->waitingShop();
        $shop->forceFill(['stripe_transfers_active' => false])->save();

        try {
            $this->confirmShop($shop);
            $this->fail('It was confirmed.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(ShopConfirmations::STRIPE_NOT_READY, $e->getMessage());
        }
        $this->assertNull($shop->fresh()->live_at);
        $this->assertNotNull($shop->fresh()->confirmation_needed_at);
    }

    public function test_the_shop_reads_that_it_is_being_checked_and_what_is_missing(): void
    {
        $shop = $this->waitingShop();
        $this->actingAs($shop->user)->get('/merchant')->assertOk()->assertSee('Local Goods is checking your shop.')->assertSee("You don't need to do anything.", false);

        $this->signIn(Role::PlatformAdmin);
        foreach ([1, 2] as $time) {
            $this->post(route('admin.shop-checks.tell', $shop), ['note' => 'Please send us your new license number.'])->assertSessionHas('status');
        }
        $this->assertSame(1, MerchantStatusChange::where('action', MerchantStatusChange::PROBLEM)->count(), 'Sent twice, saved once');

        $this->actingAs(User::findOrFail($shop->user_id))->get('/merchant')->assertOk()->assertSee('Please send us your new license number.')
            ->assertDontSee("You don't need to do anything.", false);
        $this->assertNull($shop->fresh()->live_at);
        $this->assertSame('You', MerchantApplication::where('merchant_id', $shop->id)->sole()->nextStep()['who']);
    }

    /** @return array<string, array{Role}> */
    public static function others(): array
    {
        return collect(Role::cases())->reject(fn (Role $r) => $r === Role::PlatformAdmin)->mapWithKeys(fn (Role $r) => [$r->value => [$r]])->all();
    }

    #[DataProvider('others')]
    public function test_nobody_else_sees_or_confirms(Role $role): void
    {
        $shop = $this->waitingShop();
        $login = $this->signIn($role);
        $this->get(route('admin.shop-checks'))->assertForbidden();
        $this->get(route('admin.shop-checks.show', $shop))->assertForbidden();
        $this->post(route('admin.shop-checks.confirm', $shop), $this->form($shop))->assertForbidden();

        $this->expectException(LogicException::class);
        app(ShopConfirmations::class)->confirm($shop, $login, 'Example reason.', ShopConfirmations::shown($shop));
    }

    public function test_a_shop_from_before_these_checks_is_never_asked(): void
    {
        $this->onboard();
        $shop = $this->farragut();
        $this->assertSame([null, null], [$shop->confirmation_needed_at, $shop->confirmed_at]);
        app(StripeOnboarding::class)->refresh($shop);
        $this->assertNull($shop->fresh()->confirmation_needed_at);
        $this->signIn(Role::PlatformAdmin);
        $this->get(route('admin.shop-checks.show', $shop))->assertNotFound();
    }

    public function test_a_changed_shop_sells_but_is_sent_nothing_until_confirmed_and_then_once(): void
    {
        $this->onboard();
        $this->newEmployer();
        $shop = $this->farragut();
        app(ShopConfirmations::class)->askAgain($shop, $this->staff(Role::PlatformAdmin), 'Its address changed.');
        $this->assertNotNull($shop->fresh()->live_at, 'Still live');

        $this->buy(5000);
        $this->give(5000);
        $sale = $this->spend(5000);
        $this->assertTrue($sale->isApproved());
        $payout = $sale->stripePayout;
        $this->assertSame([0, ShopConfirmations::PAYOUT_WAITS, 5000], [count($this->stripe->transfers), $payout->failure_reason, $this->farragut()->owedViaStripeCents()]);
        app(MerchantPayouts::class)->send($this->farragut());
        $this->assertCount(0, $this->stripe->transfers, 'Retry sends nothing either');
        $this->signIn(Role::Merchant);
        $this->get('/merchant')->assertOk()->assertSee('You can keep taking payments.');

        $this->confirmShop($this->farragut());
        app(MerchantPayouts::class)->send($this->farragut());
        $this->assertSame([1, 5000], [count($this->stripe->transfers), $this->stripe->transfers[0]['amount']]);
        $this->assertSame([MerchantPayout::STATUS_SENT, 0], [$payout->fresh()->status, $this->farragut()->owedViaStripeCents()]);
    }

    public function test_paying_again_after_a_reversal_waits_too(): void
    {
        $this->onboard();
        $this->newEmployer();
        $this->buy(5000);
        $this->give(5000);
        $payout = $this->spend(5000)->stripePayout;
        $this->travel(1)->minutes();
        $this->stripe->reverseTransfer($payout->stripe_transfer_id, ['amount' => 5000], 'fake-dashboard-example');
        $this->postWebhook($this->reversedEvent($payout))->assertOk();
        app(ShopConfirmations::class)->askAgain($this->farragut(), $this->admin(), 'Its name changed.');

        $again = app(PayAgain::class)->pay($payout->fresh(), 5000, 'Example reason (synthetic).', $this->admin(), (string) Str::uuid());
        $this->assertSame([1, ShopConfirmations::PAYOUT_WAITS], [count($this->stripe->transfers), $again->payout->fresh()->failure_reason]);

        $this->confirmShop($this->farragut());
        $this->assertCount(2, $this->stripe->transfers);
        $this->assertSame(MerchantPayout::STATUS_SENT, $again->payout->fresh()->status);
    }

    public function test_a_second_change_starts_the_check_over(): void
    {
        $this->onboard();
        $shop = $this->farragut();
        $admin = $this->staff(Role::PlatformAdmin);
        app(ShopConfirmations::class)->askAgain($shop, $admin, 'Its address changed.');
        app(ShopConfirmations::class)->tellShop($shop, $admin, 'Please send the lease.');
        $old = ShopConfirmations::shown($shop->fresh());
        $this->travel(5)->minutes();
        app(ShopConfirmations::class)->askAgain($shop, $admin, 'Its name changed too.');

        $this->assertNull(ShopConfirmations::noteFor($shop->fresh()));
        $this->assertNotSame($old, ShopConfirmations::shown($shop->fresh()));
    }
}
