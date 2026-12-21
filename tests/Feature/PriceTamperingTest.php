<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditPurchase;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\MerchantProduct;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\RedemptionBasket;
use App\Support\MerchantFee;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SetsMerchantFee;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Prices, tax, fees and totals come from stored data, never from what the
 * browser posts (ADR 0050, item 5). Each money form gets the fields a
 * tamperer would add (a cheaper price, a smaller total, no fee) and the
 * stored amounts must be the ones the server works out from the menu, the
 * tax table, the fee setting and the pay code. The BID program fee has its
 * own test (BidProgramFeeChargeTest: "whatever the browser sends").
 *
 * A typed amount ("Other amount", pay in person, buy credits) is the one
 * number people choose. Its limits: dollars with at most 4 digits, never
 * more than the wallet balance, and every redemption goes through
 * Redemption Fraud Detection (a hold moves no money).
 */
class PriceTamperingTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate, SetsMerchantFee;

    /** What a tamperer adds to a form. None of these names is read by any money route. */
    private const TAMPERED = [
        'price' => '0.01', 'price_cents' => 1, 'unit_price_cents' => 1, 'total' => '0.01', 'total_cents' => 1,
        'amount_cents' => 1, 'subtotal' => '0.01', 'subtotal_cents' => 1, 'tax' => '0', 'tax_cents' => 0,
        'fee' => '0', 'fee_cents' => 0, 'merchant_fee_cents' => 0, 'merchant_fee_bps' => 0, 'employer_fee_cents' => 0,
        'platform_fee_cents' => 0, 'status' => 'paid',
    ];

    private Merchant $merchant;

    private MerchantProduct $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(5, 'clear'));
        $this->merchant = Merchant::where('name', config('demo.accounts.merchant.business'))->firstOrFail();
        $this->product = $this->merchant->products()->available()->orderBy('id')->firstOrFail();
    }

    public function test_an_order_to_go_costs_the_menu_price_plus_tax_whatever_is_posted(): void
    {
        $expected = RedemptionBasket::build($this->merchant, [$this->product->id => 2], 0);
        $this->signIn(Role::Employee);

        $this->post('/employee/redeem', ['merchant_id' => $this->merchant->id, 'items' => [$this->product->id => 2], ...self::TAMPERED])->assertSessionHasNoErrors();

        $redemption = Redemption::latest('id')->firstOrFail();
        $this->assertSame($expected['total_cents'], $redemption->amount_cents);
        $this->assertGreaterThan(2 * $this->product->price_cents - 1, $redemption->amount_cents);
        $this->assertSame([$this->product->price_cents], $redemption->items()->pluck('unit_price_cents')->map(fn ($c) => (int) $c)->all());
        $this->assertSame(Redemption::STATUS_APPROVED, $redemption->status, 'The posted status is ignored too (the fake AI cleared it).');
    }

    public function test_a_pay_code_carries_the_server_total_and_the_merchant_cannot_change_it_or_the_fee(): void
    {
        $fee = $this->setMerchantFee(500, 10);
        $expected = RedemptionBasket::build($this->merchant, [$this->product->id => 1], 250);
        $this->signIn(Role::Employee);

        $this->post('/employee/pay-code', ['pay_merchant_id' => $this->merchant->id, 'items' => [$this->product->id => 1], 'amount' => '2.50', ...self::TAMPERED])
            ->assertSessionHasNoErrors();
        $code = PayCode::latest('id')->firstOrFail();
        $this->assertSame($expected['total_cents'], $code->amount_cents);

        $this->flushSession();
        $this->signIn(Role::Merchant);
        $this->post('/merchant/pay-code', ['pay_code' => $code->code])->assertSessionHasNoErrors();
        $this->post("/merchant/pay-code/{$code->id}/confirm", ['fee_change' => $fee->changeId, 'amount' => '0.01', ...self::TAMPERED])->assertSessionHasNoErrors();

        $redemption = Redemption::latest('id')->firstOrFail();
        $this->assertSame($expected['total_cents'], $redemption->amount_cents);
        $this->assertSame(500, (int) $redemption->merchant_fee_bps);
        $this->assertSame(10, (int) $redemption->merchant_fee_fixed_cents);
        $this->assertSame((new MerchantFee(500, 10))->centsOn($expected['total_cents']), (int) $redemption->merchant_fee_cents);
    }

    public function test_an_item_from_another_shops_menu_is_refused(): void
    {
        $other = MerchantProduct::where('merchant_id', '!=', $this->merchant->id)->orderBy('id')->first();
        $this->assertNotNull($other, 'The seed has a second menu.');
        $this->signIn(Role::Employee);
        $before = Redemption::count();

        $this->post('/employee/redeem', ['merchant_id' => $this->merchant->id, 'items' => [$other->id => 1]])->assertSessionHasErrors('items');

        $this->assertSame($before, Redemption::count());
    }

    public function test_buying_credits_records_the_typed_amount_and_nothing_posted_alongside_it(): void
    {
        $this->signIn(Role::EmployerAdmin);

        $this->post('/employer/purchases', ['purchase_amount' => '100.00', ...self::TAMPERED])->assertSessionHasNoErrors();

        $purchase = CreditPurchase::latest('id')->firstOrFail();
        $this->assertSame(10000, $purchase->amount_cents);
        // Simulated mode (no Stripe keys) settles it as "simulated" by design; the posted "paid" is ignored.
        $this->assertNotSame(CreditPurchase::STATUS_PAID, $purchase->status);
    }

    public function test_a_typed_amount_is_capped_by_the_balance_and_the_format(): void
    {
        $user = $this->signIn(Role::Employee);
        $balance = Employee::where('user_id', $user->id)->firstOrFail()->balanceCents();
        $before = [Redemption::count(), PayCode::count()];

        $over = number_format(($balance + 1) / 100, 2, '.', '');
        $this->post('/employee/redeem', ['merchant_id' => $this->merchant->id, 'amount' => $over])->assertSessionHasErrors('amount');
        $this->post('/employee/pay-code', ['pay_merchant_id' => $this->merchant->id, 'amount' => $over])->assertSessionHasErrors('amount', null, 'payCode');
        $this->post('/employee/redeem', ['merchant_id' => $this->merchant->id, 'amount' => '10000.00'])->assertSessionHasErrors('amount');

        $this->assertSame($before, [Redemption::count(), PayCode::count()]);
    }

    public function test_every_redemption_is_scored_and_a_hold_moves_no_money(): void
    {
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(95, 'hold'));
        $this->signIn(Role::Employee);

        $this->post('/employee/redeem', ['merchant_id' => $this->merchant->id, 'amount' => '5.00', 'status' => 'approved'])->assertSessionHasNoErrors();

        $redemption = Redemption::latest('id')->firstOrFail();
        $this->assertSame(Redemption::STATUS_UNDER_REVIEW, $redemption->status);
        $this->assertSame(0, MerchantPayout::where('redemption_id', $redemption->id)->count());
    }
}
