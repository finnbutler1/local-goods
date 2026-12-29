<?php

namespace Tests\Feature;

use App\Enums\DenialReason;
use App\Enums\Role;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\PayCodes;
use App\Services\RedemptionReviewService;
use App\Support\Money;
use App\Support\OrderAlertCursor;
use App\Support\SaleAlert;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * The merchant sale pop-up's endpoint: the same rows as "Redemptions received"
 * (both kinds of sale, every status, each worded plainly), only this
 * merchant's, initials, amount and items only, nothing for other roles, and a
 * limit on how often it is asked. The cursor is the highest id seen in one
 * database (OrderAlertCursor); every merchant page carries it (SaleAlert).
 * The tab's script is SaleAlertScriptTest, the sandbox SandboxMerchantSwitchTest,
 * the whole thing in a browser tests/e2e/merchant-sale-toast.spec.mjs.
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
        return preg_match('/data-sale-alert-'.$name.'="([^"]*)"/', $dashboard->getContent(), $m) ? $m[1] : null;
    }

    public function test_without_after_it_only_says_where_the_list_stands(): void
    {
        $this->signIn(Role::Merchant);
        $last = $this->order($this->grind(), 1240);

        $this->getJson(route('merchant.orders.new'))->assertOk()
            ->assertExactJson(['merchant' => 'Farragut Grind', 'latest' => $last->id, 'scope' => 'live', 'now' => now()->getTimestamp(), 'orders' => [], 'more' => 0])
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
        $this->assertSame($sale->employee->initials()." just bought 2× {$product->name} · ".Money::format($sale->amount_cents).' (to go)', $order['message']);
        $this->assertSame(route('merchant.dashboard', ['order' => $sale->id]).'#order-'.$sale->id, $order['url']);
        $this->assertStringNotContainsString($sale->employee->display_name, $response->getContent());
    }

    public function test_a_cleared_pay_code_payment_says_who_just_paid(): void
    {
        $this->signIn(Role::Merchant);
        $seen = OrderAlertCursor::latestFor($this->grind());
        $sale = $this->takePayment(850);

        $order = $this->poll(['after' => $seen])->json('orders.0');
        $this->assertSame(['id' => $sale->id, 'kind' => 'payment', 'state' => 'received'], array_intersect_key($order, array_flip(['id', 'kind', 'state'])));
        $this->assertSame($sale->employee->initials().' just paid $8.50 (in person)', $order['message']);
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
        $this->assertSame('Waiting for a person: $20.00 from '.$sale->employee->initials().' (in person)', $order['message']);
        $this->assertDoesNotMatchRegularExpression('/paid|bought|received|fraud|suspicious/i', $order['message']);

        $toGo = $this->order($this->grind(), 1500, Redemption::STATUS_UNDER_REVIEW);
        $this->assertSame('Waiting for a person: $15.00 from '.$toGo->employee->initials().' (to go)', $this->poll(['after' => $sale->id])->json('orders.0.message'));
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

    /** Every row the list shows is one pop-up, worded as it stands when the tab asks. */
    public function test_a_cancelled_or_denied_sale_says_so_plainly_never_bought_or_paid(): void
    {
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(90, 'hold'));
        $this->signIn(Role::Merchant);
        $seen = OrderAlertCursor::latestFor($this->grind());
        $cancelled = $this->takePayment(850);
        app(RedemptionReviewService::class)->cancel($cancelled, $this->grind()->user);
        $product = $this->grind()->products()->orderBy('id')->firstOrFail();
        $denied = $this->orderToGo($this->grind(), [$product->id => 1]);
        app(RedemptionReviewService::class)->deny($denied, User::factory()->role(Role::BidAdmin)->create(), 'No purchase.', DenialReason::NoPurchase);

        $orders = $this->poll(['after' => $seen])->json('orders');
        $who = $this->jordan()->initials();
        $this->assertSame([$cancelled->id, $denied->id], array_column($orders, 'id'));
        $this->assertSame(['cancelled', 'denied'], array_column($orders, 'state'));
        $this->assertSame("Cancelled: \$8.50 from {$who} (in person), not owed", $orders[0]['message']);
        $this->assertSame("Not approved: 1× {$product->name} · ".Money::format($denied->amount_cents)." from {$who} (to go), not owed", $orders[1]['message']);
        foreach ($orders as $order) {
            $this->assertDoesNotMatchRegularExpression('/paid|bought|fraud|suspicious/i', $order['message']);
        }
    }

    /** The pop-up reads the list's own query: what the list gains, the pop-up says, and nothing else. */
    public function test_the_pop_ups_are_the_new_rows_of_redemptions_received(): void
    {
        $this->signIn(Role::Merchant);
        $seen = OrderAlertCursor::latestFor($this->grind());
        $this->order($this->grind(), 1240);
        $this->order($this->grind(), 900, Redemption::STATUS_UNDER_REVIEW, Redemption::CHANNEL_IN_PERSON);
        $this->order($this->grind(), 700, Redemption::STATUS_REJECTED);
        $this->order($this->elsewhere(), 500);

        $page = $this->get(route('merchant.dashboard'))->assertOk()->getContent();
        preg_match_all('/id="order-(\d+)"/', $page, $rows);
        $newRows = array_values(array_filter(array_map('intval', $rows[1]), fn (int $id) => $id > $seen));
        sort($newRows);

        $this->assertCount(3, $newRows);
        $this->assertSame($newRows, array_column($this->poll(['after' => $seen])->json('orders'), 'id'));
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

    /**
     * Live, 2026-12-10: after=1962 answered latest 1963 with no orders, so the tab moved past
     * 1963 without a pop-up. The sale landed between the list read and the `latest` read. Here
     * it lands just before the poll reads max(id), on this connection (MysqlSaleAlertRaceTest
     * commits it from a second MySQL connection): it is listed, or `latest` doesn't name it.
     */
    public function test_a_sale_landing_while_the_poll_answers_is_never_in_latest_without_being_listed(): void
    {
        $this->signIn(Role::Merchant);
        $before = $this->order($this->grind(), 1240);
        $landed = null;
        DB::beforeExecuting(function (string $sql) use (&$landed) {
            if ($landed === null && str_contains(strtolower($sql), 'select max(')) {
                $landed = false;
                $landed = $this->order($this->grind(), 1850, Redemption::STATUS_UNDER_REVIEW);
            }
        });

        $answer = $this->poll(['after' => $before->id])->json();

        $this->assertInstanceOf(Redemption::class, $landed, 'the sale never landed');
        $this->assertSame($landed->id, $answer['latest']);
        $this->assertSame([$landed->id], array_column($answer['orders'], 'id'), 'Every sale up to `latest` is listed');
        $this->assertSame('Waiting for a person: $18.50 from J.R. (to go)', $answer['orders'][0]['message']);
    }

    /** A sale that lands just after `latest` was read waits for the next poll: not listed, not in `latest`. */
    public function test_a_sale_landing_after_latest_was_read_waits_for_the_next_poll(): void
    {
        $this->signIn(Role::Merchant);
        $before = $this->order($this->grind(), 1240);
        $landed = null;
        DB::listen(function ($query) use (&$landed) {
            if ($landed === null && str_contains(strtolower($query->sql), 'select max(')) {
                $landed = false;
                $landed = $this->order($this->grind(), 1850);
            }
        });

        $first = $this->poll(['after' => $before->id])->json();
        $this->assertInstanceOf(Redemption::class, $landed, 'the sale never landed');
        $this->assertSame($before->id, $first['latest']);
        $this->assertSame([], $first['orders']);

        $next = $this->poll(['after' => $first['latest']])->json();
        $this->assertSame([$landed->id], array_column($next['orders'], 'id'));
    }

    public function test_nobody_else_gets_it(): void
    {
        $this->order($this->grind(), 500);
        foreach ([Role::Employee, Role::EmployerAdmin, Role::PlatformAdmin, Role::BidAdmin] as $role) {
            $this->signIn($role);
            $this->getJson(route('merchant.orders.new', ['after' => 0]))->assertForbidden();
        }
        $this->assertNull(SaleAlert::merchantFor(User::factory()->role(Role::Judge)->create()), 'A judge is not a merchant');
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

    public function test_every_merchant_page_carries_it(): void
    {
        $this->signIn(Role::Merchant);
        $order = $this->order($this->grind(), 1240);

        foreach (['merchant.dashboard', 'merchant.menu', 'account', 'account.data'] as $page) {
            $this->get(route($page))->assertOk()
                ->assertSee('data-sale-alert ', false)
                ->assertSee('data-sale-alert-url="'.route('merchant.orders.new').'"', false)
                ->assertSee('data-sale-alert-after="'.$order->id.'"', false)
                ->assertSee('data-sale-alert-scope="live"', false)
                ->assertSee('data-sale-alert-since="'.now()->getTimestamp().'"', false)
                ->assertDontSee('data-sale-alert-own', false)
                // The toast area it shows them in, with its polite line, is there before any sale.
                ->assertSee('data-toast-host', false)
                ->assertSee('data-toast-template', false)
                ->assertSee('data-toast-live role="status" aria-live="polite"', false);
        }
        $this->get(route('merchant.dashboard'))->assertSee('id="order-'.$order->id.'"', false)->assertSee('data-sale-alert-sound', false);
        $this->get(route('merchant.dashboard'))->assertDontSee('data-order-alert', false);
    }

    public function test_no_other_role_carries_it(): void
    {
        foreach ([Role::Employee, Role::EmployerAdmin, Role::PlatformAdmin, Role::BidAdmin] as $role) {
            $this->signIn($role);
            $this->get(route('account'))->assertOk()->assertDontSee('data-sale-alert', false);
        }
    }
}
