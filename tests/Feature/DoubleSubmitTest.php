<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditAllocation;
use App\Models\CreditPurchase;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SubmitsRealForms;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * The same form sent twice does its work once, and the second answer is the
 * first one's (ADR 0052). Every form here is read from the real page.
 */
class DoubleSubmitTest extends TestCase
{
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use SubmitsRealForms;
    use UsesFakeStripe;

    private FakeClaudeClient $ai;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->answer('clear');
    }

    private function answer(string $decision): void
    {
        $this->app->instance(ClaudeClient::class, $this->ai = FakeClaudeClient::verdict($decision === 'clear' ? 5 : 80, $decision));
    }

    private function shop(string $name = 'Farragut Grind'): Merchant
    {
        return Merchant::where('name', $name)->firstOrFail();
    }

    private function orderForm(string $amount = '6.50'): array
    {
        return $this->formOn(route('shops.show', ['merchant' => $this->shop()->id, 'pay' => 'to-go']), route('employee.redeem')) + ['amount' => $amount];
    }

    private function giftForm(array $fields): array
    {
        return $this->formOn(route('employer.dashboard'), route('employer.allocations.store'), ['mode' => $fields['mode']]) + $fields;
    }

    private function buyForm(string $amount): array
    {
        return $this->formOn(route('employer.dashboard'), route('employer.purchases.store')) + ['purchase_amount' => $amount];
    }

    // ---- Orders

    public function test_an_order_sent_twice_is_charged_and_checked_once(): void
    {
        $employee = $this->signIn(Role::Employee)->employee()->first();
        [$before, $orders] = [$employee->balanceCents(), Redemption::count()];
        $form = $this->orderForm();

        $first = $this->messageAfter($this->post(route('employee.redeem'), $form));
        $second = $this->messageAfter($this->post(route('employee.redeem'), $form));

        $this->assertSame(['orders' => 1, 'charged' => 650, 'fraud checks' => 1],
            ['orders' => Redemption::count() - $orders, 'charged' => $before - $employee->balanceCents(), 'fraud checks' => count($this->ai->calls)]);
        $this->assertStringStartsWith('status: $6.50 at Farragut Grind approved.', $first);
        $this->assertStringStartsWith($first, $second);
    }

    // ---- Giving credits

    public function test_a_gift_to_one_person_sent_twice_is_given_once(): void
    {
        $this->signIn(Role::EmployerAdmin);
        $this->buyCredits(100000);
        $employee = Employee::orderBy('id')->firstOrFail();
        $before = $employee->balanceCents();
        $form = $this->giftForm(['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => 'recognition', 'amount' => '25', 'employee_id' => $employee->id]);

        $first = $this->messageAfter($this->post(route('employer.allocations.store'), $form));
        $second = $this->messageAfter($this->post(route('employer.allocations.store'), $form));

        $this->assertSame(2500, $employee->balanceCents() - $before);
        $this->assertStringStartsWith('status: $25.00 recognition credit sent to', $first);
        $this->assertStringStartsWith($first, $second);
    }

    public function test_a_bulk_gift_sent_twice_is_given_once(): void
    {
        $this->signIn(Role::EmployerAdmin);
        $this->buyCredits(100000);
        [$gifts, $balance] = [CreditAllocation::count(), Employer::orderBy('id')->first()->balanceCents()];
        $form = $this->giftForm(['mode' => 'bulk', 'tax_cover' => 'employee', 'recipients' => 'all', 'occasion' => 'recognition', 'amount' => '5']);

        $first = $this->messageAfter($this->post(route('employer.allocations.store'), $form));
        $second = $this->messageAfter($this->post(route('employer.allocations.store'), $form));

        $this->assertSame([40, 20000], [CreditAllocation::count() - $gifts, $balance - Employer::orderBy('id')->first()->balanceCents()]);
        $this->assertStringStartsWith($first, $second);
    }

    // ---- Buying credits

    public function test_a_simulated_purchase_sent_twice_adds_the_credits_once(): void
    {
        $this->signIn(Role::EmployerAdmin);
        [$count, $balance] = [CreditPurchase::count(), Employer::orderBy('id')->first()->balanceCents()];
        $form = $this->buyForm('100');

        $first = $this->messageAfter($this->post(route('employer.purchases.store'), $form));
        $second = $this->messageAfter($this->post(route('employer.purchases.store'), $form));

        $this->assertSame([1, 10000], [CreditPurchase::count() - $count, Employer::orderBy('id')->first()->balanceCents() - $balance]);
        $this->assertStringStartsWith('status: $100.00 in credits added', $first);
        $this->assertStringStartsWith($first, $second);
    }

    public function test_a_stripe_purchase_sent_twice_is_one_purchase_and_the_same_payment_page(): void
    {
        $this->fakeStripe();
        $this->signIn(Role::EmployerAdmin);
        $count = CreditPurchase::count();
        $form = $this->buyForm('100');

        $first = $this->post(route('employer.purchases.store'), $form)->headers->get('Location');
        $second = $this->post(route('employer.purchases.store'), $form)->headers->get('Location');

        $this->assertSame(1, CreditPurchase::count() - $count);
        $this->assertSame($first, $second);
    }

    // ---- Paying in person

    public function test_asking_for_a_pay_code_twice_keeps_the_first_code(): void
    {
        $this->signIn(Role::Employee);
        $form = $this->payCodeForm();

        $this->post(route('employee.pay-code.store'), $form)->assertSessionHasNoErrors();
        $code = PayCode::latest('id')->firstOrFail();
        $this->post(route('employee.pay-code.store'), $form)->assertSessionHasNoErrors();

        $this->assertSame([$code->id, 'active'], [PayCode::latest('id')->firstOrFail()->id, $code->fresh()->status]);
    }

    public function test_the_merchant_confirming_twice_sees_the_payment_again_not_an_error(): void
    {
        $code = $this->codeAtTheCounter();
        $this->post(route('merchant.pay-code.lookup'), ['pay_code' => $code->code])->assertSessionHasNoErrors();
        $orders = Redemption::count();

        $first = $this->messageAfter($this->post(route('merchant.pay-code.confirm', $code)));
        $second = $this->post(route('merchant.pay-code.confirm', $code))->assertSessionHasNoErrors();

        $this->assertSame([1, 1], [Redemption::count() - $orders, count($this->ai->calls)]);
        $this->assertStringStartsWith($first, $this->messageAfter($second));
    }

    private function payCodeForm(): array
    {
        return $this->formOn(route('shops.show', ['merchant' => $this->shop()->id, 'pay' => 'in-person']), route('employee.pay-code.store')) + ['amount' => '6.50'];
    }

    /** A live code, with the merchant signed in. */
    private function codeAtTheCounter(): PayCode
    {
        $this->signIn(Role::Employee);
        $this->post(route('employee.pay-code.store'), $this->payCodeForm())->assertSessionHasNoErrors();
        $this->signIn(Role::Merchant);

        return PayCode::latest('id')->firstOrFail();
    }

    private function buyCredits(int $cents): void
    {
        app(CreditLedger::class)->purchase(Employer::orderBy('id')->firstOrFail(), $cents, 'EXAMPLE-1');
    }
}
