<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\PayCodes;
use App\Support\Money;
use App\Support\OrderAlertCursor;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * The new-order alert's endpoint: both kinds of sale (to-go orders and pay-code
 * payments), only this merchant's, initials, amount and items only, nothing for
 * other roles, and a limit on how often it is asked. The cursor is the highest
 * id seen in one database (OrderAlertCursor); the tab's script is
 * OrderAlertScriptTest, the sandbox SandboxMerchantSwitchTest.
 */
class MerchantNewOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Jordan's seeded balance covers the payments below on this date (as MerchantPayInPersonTest).
        Carbon::setTestNow(Carbon::parse('2026-10-20 12:00', 'America/New_York'));
        $this->seed(DatabaseSeeder::class);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(5, 'clear'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function grind(): Merchant
    {
        return Merchant::where('name', config('demo.accounts.merchant.business'))->firstOrFail();
    }

    private function elsewhere(): Merchant
    {
        return Merchant::where('id', '!=', $this->grind()->id)->orderBy('id')->firstOrFail();
    }

    private function jordan(): Employee
    {
        return Employee::orderBy('id')->firstOrFail();
    }

    /** A sale written directly (for the cursor rules); the real paths are below. */
    private function order(Merchant $merchant, int $cents, string $status = Redemption::STATUS_APPROVED, string $channel = Redemption::CHANNEL_TO_GO, ?Employee $employee = null): Redemption
    {
        return Redemption::create([
            'employee_id' => ($employee ?? $this->jordan())->id,
            'merchant_id' => $merchant->id,
            'amount_cents' => $cents,
            'status' => $status,
            'channel' => $channel,
            'scored_by' => 'test',
            'signals' => [],
        ]);
    }

    /** A to-go order from the wallet, with menu items, as the employee; then back to the merchant. */
    private function orderToGo(Merchant $merchant, array $items): Redemption
    {
        $this->signIn(Role::Employee);
        $this->post(route('employee.redeem'), ['merchant_id' => $merchant->id, 'items' => $items])->assertSessionHasNoErrors();
        $this->signIn(Role::Merchant);

        return Redemption::orderByDesc('id')->firstOrFail();
    }

    /** The cashier's Enter pay code → Confirm payment, as the Farragut Grind login. */
    private function takePayment(int $cents): Redemption
    {
        $payCode = app(PayCodes::class)->issue($this->jordan(), $this->grind(), $cents);
        $this->signIn(Role::Merchant);
        $this->post(route('merchant.pay-code.lookup'), ['pay_code' => $payCode->code])->assertSessionHasNoErrors();
        $this->post(route('merchant.pay-code.confirm', $payCode))->assertRedirect(route('merchant.dashboard').'#take-payment');

        return Redemption::where('channel', Redemption::CHANNEL_IN_PERSON)->orderByDesc('id')->firstOrFail();
    }

    private function poll(array $query = []): TestResponse
    {
        return $this->getJson(route('merchant.orders.new', $query + ['scope' => 'live']))->assertOk();
    }

    private function cursorOn(TestResponse $dashboard, string $name): ?string
    {
        return preg_match('/data-order-alert-'.$name.'="([^"]*)"/', $dashboard->getContent(), $m) ? $m[1] : null;
    }

    public function test_without_after_it_only_says_where_the_list_stands(): void
    {
        $this->signIn(Role::Merchant);
        $last = $this->order($this->grind(), 1240);

        $this->getJson(route('merchant.orders.new'))->assertOk()
            ->assertExactJson(['latest' => $last->id, 'scope' => 'live', 'now' => now()->getTimestamp(), 'orders' => [], 'more' => 0])
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_a_to_go_order_says_so_with_its_items_initials_and_amount(): void
    {
        $this->signIn(Role::Merchant);
        $seen = OrderAlertCursor::latestFor($this->grind());
        $product = $this->grind()->products()->orderBy('id')->firstOrFail();
        $sale = $this->orderToGo($this->grind(), [$product->id => 2]);

        $response = $this->poll(['after' => $seen]);
        $order = $response->json('orders.0');
        $this->assertSame($sale->id, $response->json('latest'));
        $this->assertSame('to_go_order', $order['kind']);
        $this->assertSame('received', $order['state']);
        $this->assertSame("2× {$product->name}", $order['summary']);
        $this->assertSame('New to-go order from '.$sale->employee->initials().": 2× {$product->name} · ".Money::format($sale->amount_cents), $order['message']);
        $this->assertSame(route('merchant.dashboard', ['order' => $sale->id]).'#order-'.$sale->id, $order['url']);
        $this->assertStringNotContainsString($sale->employee->display_name, $response->getContent());
    }

    public function test_a_pay_code_payment_says_payment_received(): void
    {
        $this->signIn(Role::Merchant);
        $seen = OrderAlertCursor::latestFor($this->grind());
        $sale = $this->takePayment(850);

        $order = $this->poll(['after' => $seen])->json('orders.0');
        $this->assertSame(['id' => $sale->id, 'kind' => 'payment', 'state' => 'received'], array_intersect_key($order, array_flip(['id', 'kind', 'state'])));
        $this->assertSame('Payment received: $8.50 from '.$sale->employee->initials(), $order['message']);
    }

    public function test_a_held_pay_code_payment_says_waiting_for_review_never_paid(): void
    {
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(90, 'hold'));
        $this->signIn(Role::Merchant);
        $seen = OrderAlertCursor::latestFor($this->grind());
        $sale = $this->takePayment(2000);
        $this->assertTrue($sale->isUnderReview());

        $order = $this->poll(['after' => $seen])->json('orders.0');
        $this->assertSame('waiting_for_review', $order['state']);
        $this->assertSame('Waiting for review: payment of $20.00 from '.$sale->employee->initials(), $order['message']);
        $this->assertDoesNotMatchRegularExpression('/paid|received|fraud|suspicious/i', $order['message']);

        $toGo = $this->order($this->grind(), 1500, Redemption::STATUS_UNDER_REVIEW);
        $this->assertSame('Waiting for review: to-go order from '.$toGo->employee->initials().' · $15.00', $this->poll(['after' => $sale->id])->json('orders.0.message'));
    }

    /** The tab that took the payment doesn't alert for it; every other tab and device does. */
    public function test_no_double_alert_for_the_tab_that_took_the_payment(): void
    {
        $this->signIn(Role::Merchant);
        $otherTab = $this->cursorOn($this->get(route('merchant.dashboard')), 'after');
        $sale = $this->takePayment(850);

        // The page shown right after Confirm payment starts past it, and names it as its own.
        $page = $this->get(route('merchant.dashboard'))->assertOk();
        $this->assertGreaterThanOrEqual($sale->id, (int) $this->cursorOn($page, 'after'));
        $this->assertSame((string) $sale->id, $this->cursorOn($page, 'own'));
        $this->poll(['after' => $this->cursorOn($page, 'after')])->assertJsonPath('orders', []);

        // Only that one page: the next one has no "own".
        $this->assertNull($this->cursorOn($this->get(route('merchant.dashboard')), 'own'));

        // Another tab still has the older cursor and is told.
        $this->assertSame([$sale->id], array_column($this->poll(['after' => $otherTab])->json('orders'), 'id'));
    }

    public function test_another_merchants_sales_of_either_kind_never_show(): void
    {
        $this->signIn(Role::Merchant);
        $seen = OrderAlertCursor::latestFor($this->grind());
        $stranger = Employee::where('id', '!=', $this->jordan()->id)->orderBy('id')->firstOrFail();
        $this->order($this->elsewhere(), 7777, Redemption::STATUS_APPROVED, Redemption::CHANNEL_TO_GO, $stranger);
        $this->order($this->elsewhere(), 6666, Redemption::STATUS_UNDER_REVIEW, Redemption::CHANNEL_IN_PERSON, $stranger);
        $mine = $this->order($this->grind(), 1240);

        $response = $this->poll(['after' => $seen]);
        $this->assertSame([$mine->id], array_column($response->json('orders'), 'id'));
        $this->assertSame($mine->id, $response->json('latest'));
        $this->assertStringNotContainsString('77.77', $response->getContent());
        $this->assertStringNotContainsString('66.66', $response->getContent());

        // Even with a cursor from another database (matched by time), only this merchant's.
        $byTime = $this->poll(['after' => 0, 'scope' => 'sb-0123456789abcdef', 'since' => now()->subMinute()->getTimestamp()]);
        $this->assertSame([$mine->id], array_column($byTime->json('orders'), 'id'));
    }

    public function test_rejected_sales_are_not_sales(): void
    {
        $this->signIn(Role::Merchant);
        $seen = OrderAlertCursor::latestFor($this->grind());
        $this->order($this->grind(), 900, Redemption::STATUS_REJECTED);

        $this->poll(['after' => $seen])->assertJsonPath('orders', [])->assertJsonPath('latest', $seen);
    }

    /** A cursor from another database (live before a sandbox, a sandbox before Start over). */
    public function test_a_cursor_from_another_database_is_matched_by_time_at_most_an_hour_back(): void
    {
        $this->signIn(Role::Merchant);
        $old = $this->order($this->grind(), 300);
        $old->forceFill(['created_at' => now()->subHours(2)])->save();
        $recent = $this->order($this->grind(), 1240);
        $recent->forceFill(['created_at' => now()->subMinutes(5)])->save();
        // A cursor id far above anything here, as a live MySQL id would be in a fresh sandbox.
        $after = $recent->id + 10_000;

        $sameScope = $this->poll(['after' => $after]);
        $this->assertSame([], $sameScope->json('orders'), 'Same database: by id only');

        $other = ['after' => $after, 'scope' => 'sb-0123456789abcdef'];
        $this->assertSame([$recent->id], array_column($this->poll($other + ['since' => now()->subMinutes(10)->getTimestamp()])->json('orders'), 'id'));
        $this->assertSame([$recent->id], array_column($this->poll($other + ['since' => 0])->json('orders'), 'id'), 'Never more than an hour back');
        $this->assertSame([], $this->poll($other + ['since' => now()->subMinute()->getTimestamp()])->json('orders'));
        $this->assertSame([], $this->poll($other)->json('orders'), 'Without since, only where the list stands');
        $this->assertSame($recent->id, $this->poll($other)->json('latest'));
    }

    public function test_a_tab_from_before_scopes_keeps_the_old_rule(): void
    {
        $this->signIn(Role::Merchant);
        $seen = OrderAlertCursor::latestFor($this->grind());
        $mine = $this->order($this->grind(), 1240);

        $json = $this->getJson(route('merchant.orders.new', ['after' => $seen]))->assertOk()->json();
        $this->assertSame([$mine->id], array_column($json['orders'], 'id'));
    }

    public function test_a_big_batch_is_capped_and_counted(): void
    {
        $this->signIn(Role::Merchant);
        $seen = OrderAlertCursor::latestFor($this->grind());
        foreach (range(1, 7) as $i) {
            $this->order($this->grind(), 100 * $i);
        }

        $json = $this->poll(['after' => $seen])->json();
        $this->assertCount(5, $json['orders']);
        $this->assertSame(2, $json['more']);
    }

    public function test_bad_values_are_refused(): void
    {
        $this->signIn(Role::Merchant);
        $this->getJson(route('merchant.orders.new', ['after' => 'x']))->assertStatus(422);
        $this->getJson(route('merchant.orders.new', ['after' => 1, 'scope' => 'sb-NOT-A-SCOPE']))->assertStatus(422);
        $this->getJson(route('merchant.orders.new', ['after' => 1, 'scope' => 'live', 'since' => 'yesterday']))->assertStatus(422);
        $this->getJson(route('merchant.orders.new', ['after' => 1, 'scope' => 'live', 'since' => '99999999999999999']))->assertStatus(422);
    }

    public function test_nobody_else_gets_it(): void
    {
        $this->order($this->grind(), 500);
        foreach ([Role::Employee, Role::EmployerAdmin, Role::PlatformAdmin, Role::BidAdmin] as $role) {
            $this->signIn($role);
            $this->getJson(route('merchant.orders.new', ['after' => 0]))->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->getJson(route('merchant.orders.new'))->assertUnauthorized();
    }

    public function test_a_merchant_login_with_no_business_gets_nothing(): void
    {
        $this->actingAs(User::factory()->role(Role::Merchant)->create());
        $this->getJson(route('merchant.orders.new'))->assertForbidden();
    }

    public function test_it_is_limited_to_sixty_a_minute(): void
    {
        $this->signIn(Role::Merchant);
        for ($i = 1; $i <= 60; $i++) {
            $this->assertNotSame(429, $this->getJson(route('merchant.orders.new'))->getStatusCode(), "request {$i}");
        }
        $this->getJson(route('merchant.orders.new'))->assertStatus(429);
    }

    public function test_the_dashboard_carries_the_alert_and_row_anchors(): void
    {
        $this->signIn(Role::Merchant);
        $order = $this->order($this->grind(), 1240);

        $this->get(route('merchant.dashboard'))->assertOk()
            ->assertSee('data-order-alert', false)
            ->assertSee('data-order-alert-after="'.$order->id.'"', false)
            ->assertSee('data-order-alert-scope="live"', false)
            ->assertSee('data-order-alert-since="'.now()->getTimestamp().'"', false)
            ->assertDontSee('data-order-alert-own', false)
            ->assertSee('aria-live="polite"', false)
            ->assertSee('id="order-'.$order->id.'"', false);
    }
}
