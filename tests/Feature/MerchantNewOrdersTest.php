<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The new-order alert's endpoint: only this merchant's orders, initials and
 * amount only, nothing for other roles, and a limit on how often it is asked.
 */
class MerchantNewOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function grind(): Merchant
    {
        return Merchant::where('name', config('demo.accounts.merchant.business'))->firstOrFail();
    }

    private function order(Merchant $merchant, int $cents, string $status = Redemption::STATUS_APPROVED, string $channel = Redemption::CHANNEL_TO_GO): Redemption
    {
        return Redemption::create([
            'employee_id' => Employee::orderBy('id')->firstOrFail()->id,
            'merchant_id' => $merchant->id,
            'amount_cents' => $cents,
            'status' => $status,
            'channel' => $channel,
            'scored_by' => 'test',
            'signals' => [],
        ]);
    }

    private function elsewhere(): Merchant
    {
        return Merchant::where('id', '!=', $this->grind()->id)->orderBy('id')->firstOrFail();
    }

    public function test_without_after_it_only_says_where_the_list_stands(): void
    {
        $this->signIn(Role::Merchant);
        $last = $this->order($this->grind(), 1240);

        $this->getJson(route('merchant.orders.new'))->assertOk()
            ->assertExactJson(['latest' => $last->id, 'orders' => [], 'more' => 0])
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_it_returns_only_this_merchants_new_orders_as_initials_and_amount(): void
    {
        $this->signIn(Role::Merchant);
        $seen = (int) Redemption::max('id');
        $mine = $this->order($this->grind(), 1240);
        $held = $this->order($this->grind(), 2000, Redemption::STATUS_UNDER_REVIEW, Redemption::CHANNEL_IN_PERSON);
        $this->order($this->grind(), 900, Redemption::STATUS_REJECTED);
        $this->order($this->elsewhere(), 7777);

        $response = $this->getJson(route('merchant.orders.new', ['after' => $seen]))->assertOk();
        $response->assertExactJson([
            'latest' => $held->id,
            'more' => 0,
            'orders' => [
                ['id' => $mine->id, 'initials' => $mine->employee->initials(), 'amount' => '$12.40', 'status' => 'approved', 'channel' => 'to_go',
                    'url' => route('merchant.dashboard', ['order' => $mine->id]).'#order-'.$mine->id],
                ['id' => $held->id, 'initials' => $held->employee->initials(), 'amount' => '$20.00', 'status' => 'under_review', 'channel' => 'in_person',
                    'url' => route('merchant.dashboard', ['order' => $held->id]).'#order-'.$held->id],
            ],
        ]);
        $this->assertStringNotContainsString($mine->employee->display_name, $response->getContent());
        $this->assertStringNotContainsString('77.77', $response->getContent());

        // Asking again from the new latest finds nothing.
        $this->getJson(route('merchant.orders.new', ['after' => $held->id]))->assertOk()->assertJsonPath('orders', []);
    }

    public function test_a_big_batch_is_capped_and_counted(): void
    {
        $this->signIn(Role::Merchant);
        $seen = (int) Redemption::max('id');
        foreach (range(1, 7) as $i) {
            $this->order($this->grind(), 100 * $i);
        }

        $json = $this->getJson(route('merchant.orders.new', ['after' => $seen]))->assertOk()->json();
        $this->assertCount(5, $json['orders']);
        $this->assertSame(2, $json['more']);
    }

    public function test_a_bad_after_is_refused(): void
    {
        $this->signIn(Role::Merchant);
        $this->getJson(route('merchant.orders.new', ['after' => 'x']))->assertStatus(422);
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
            ->assertSee('aria-live="polite"', false)
            ->assertSee('id="order-'.$order->id.'"', false);
    }
}
