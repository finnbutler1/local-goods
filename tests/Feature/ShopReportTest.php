<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\Redemption;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\Reports\Period;
use App\Services\Reports\Report;
use App\Services\Reports\ShopReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Concerns\ReadsReports;
use Tests\TestCase;

/** A shop's own report (ADR 0060), counted by hand. */
class ShopReportTest extends TestCase
{
    use PlacesMerchantsInTheDistrict, ReadsReports, RefreshDatabase;

    private Merchant $shop;

    /** @var Collection<int, Employee> */
    private Collection $people;

    /** July: 5 people. August: the same 5 and 5 new ones. September: 5 back and 1 new. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo($this->dc('2026-07-01 09:00'));
        $employer = Employer::create(['name' => 'Example Employer', 'monthly_allowance_cents' => 15000, 'staff_count' => 30, 'district_id' => $this->inTheDistrict()['district_id']]);
        $this->shop = Merchant::create(['name' => 'Example Cafe', 'category' => 'cafe', 'address' => '1 Test St NW', ...$this->inTheDistrict()]);
        $this->people = Collection::times(11, fn ($n) => Employee::create(['employer_id' => $employer->id, 'display_name' => "Test Person{$n}"]));
        app(CreditLedger::class)->purchase($employer, 1000000, 'TEST');
        $this->people->each(fn (Employee $e) => app(CreditLedger::class)->allocate($employer, $e, 80000));
        foreach (['07' => range(0, 4), '08' => range(0, 9), '09' => [0, 1, 2, 3, 4, 10]] as $month => $who) {
            foreach ($who as $n) {
                $this->pay($n, 5000, "2026-{$month}-12 12:00");
            }
        }
        app(CreditLedger::class)->payout($this->shop, 25000, MerchantPayout::STATUS_SIMULATED, $this->dc('2026-08-07 10:00'));
    }

    private function dc(string $at): Carbon
    {
        return Carbon::parse($at, 'America/New_York')->utc();
    }

    private function pay(int $person, int $cents, string $at, string $status = Redemption::STATUS_APPROVED): Redemption
    {
        $at = $this->dc($at);
        $sale = Redemption::create(['employee_id' => $this->people[$person]->id, 'merchant_id' => $this->shop->id, 'amount_cents' => $cents, 'status' => $status, 'scored_by' => 'seed', 'created_at' => $at]);
        CreditLedgerEntry::create(['redemption_id' => $sale->id, 'employee_id' => $sale->employee_id, 'type' => CreditLedgerEntry::TYPE_REDEMPTION, 'amount_cents' => -$cents, 'description' => 'Synthetic test line', 'created_at' => $at]);
        if ($status === Redemption::STATUS_APPROVED) {
            app(CreditLedger::class)->creditMerchant($sale, $at);
        }

        return $sale;
    }

    private function report(string $key, string $at): Report
    {
        $this->travelTo($this->dc($at));
        $reports = new ShopReport($this->shop, true);

        return $reports->for(Period::pick($key, $reports->choices(), now('America/New_York')), 'Test');
    }

    public function test_a_month_counted_by_hand(): void
    {
        $figures = $this->figures($this->report('2026-08', '2026-10-06 12:00'));

        $this->assertSame(['Sales, less refunds' => 50000, 'Payments' => 10], $figures['Sales through Local Goods']);
        $this->assertSame(['First time paying with Local Goods' => 5, 'Paid here with Local Goods before' => 5, 'Came back in this period' => 0], $figures['Customers']);
        $this->assertSame(['Up $250.00 (100%)', '10, from 5'], array_values($figures['Change from July 2026']));
        $this->assertSame(['Payouts sent' => 25000], $figures['Paid out to you in August 2026']);
        $this->assertSame(['Expected: goes out next' => 80000], $figures['Owed to you now']);
    }

    public function test_customers_are_counts_only_for_nobody_or_five(): void
    {
        $this->assertSame([null, null, 0], array_values($this->figures($this->report('2026-09', '2026-10-06 12:00'))['Customers']), 'One new person: neither side shows');
        $this->assertSame([5, 0, 0], array_values($this->figures($this->report('2026-07', '2026-10-06 12:00'))['Customers']));
        $this->assertSame([10, 0, 5], array_values($this->figures($this->report('2026-Q3', '2026-09-01 12:00'))['Customers']), 'August\'s customers are new to the quarter');
    }

    public function test_customers_who_came_back_in_the_period(): void
    {
        $again = fn (string $period) => $this->figures($this->report($period, '2026-10-06 12:00'))['Customers']['Came back in this period'];
        $this->assertSame(5, $again('2026-Q3'), '5 of 11, and 6 came once');

        foreach (range(0, 3) as $n) {
            $this->pay($n, 5000, '2026-08-20 12:00');
        }
        $this->assertNull($again('2026-08'), '4 of 10');
        $this->pay(4, 5000, '2026-08-21 12:00');
        $this->assertSame(5, $again('2026-08'));
        $this->pay(5, 5000, '2026-08-22 12:00');
        $this->assertNull($again('2026-08'), '6 did and 4 did not');
    }

    public function test_it_opens_with_a_title_and_a_summary(): void
    {
        $august = $this->report('2026-08', '2026-10-06 12:00');
        $this->assertSame(['Shop report', '10 customers made 10 payments at your shop, spending $500.', 'Finished month.'], [$august->title, $august->summary, $august->status]);
        $this->assertSame('Customers made 6 payments at your shop, spending $300.', $this->report('2026-09', '2026-10-06 12:00')->summary, 'One new customer: no count');
        $this->assertStringContainsString('No earlier month to compare yet.', $this->notes($this->report('2026-07', '2026-10-06 12:00')));
        $this->assertSame('No sales through Local Goods this month.', $this->report('2026-10', '2026-11-06 12:00')->summary);
    }

    public function test_what_waits_says_what_it_waits_for_and_a_held_payment_is_apart(): void
    {
        $sale = $this->pay(0, 4200, '2026-10-01 12:00');
        MerchantPayout::create(['merchant_id' => $this->shop->id, 'redemption_id' => $sale->id, 'amount_cents' => 4200, 'status' => MerchantPayout::STATUS_OWED]);
        $this->pay(1, 7700, '2026-10-02 12:00', Redemption::STATUS_UNDER_REVIEW);
        $report = $this->report('2026-09', '2026-10-06 12:00');

        $this->assertSame(['Expected: goes out next' => 80000, 'Waiting' => 4200, 'Not owed yet: a person is still deciding' => 7700], $this->figures($report)['Owed to you now']);
        $this->assertStringContainsString('It waits until your Stripe setup is finished.', $this->notes($report));

        $this->shop->forceFill(['stripe_account_id' => 'acct_fake', 'stripe_transfers_active' => true])->save();
        $this->assertSame(84200, $this->figures($this->report('2026-09', '2026-10-06 12:00'))['Owed to you now']['Expected: goes out next']);
    }

    public function test_the_page_and_the_file_say_the_same_and_name_no_customer(): void
    {
        $this->travelTo($this->dc('2026-10-06 12:00'));
        $login = User::factory()->role(Role::Merchant)->create();
        $this->shop->forceFill(['user_id' => $login->id])->save();
        $this->actingAs($login);
        $page = $this->get('/merchant/reports?period=2026-08')->assertOk()->assertDontSee('Test Person')->assertDontSee('T.P.');

        $this->assertPageAndFileAgree($page, $this->get('/merchant/reports.csv?period=2026-08')->assertOk(), $this->report('2026-08', '2026-10-06 12:00'));
        $this->assertHonestWords($page);
    }
}
