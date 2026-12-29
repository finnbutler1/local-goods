<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\CreditLedger;
use App\Services\Reports\DistrictReport;
use App\Services\Reports\Measures;
use App\Services\Reports\Period;
use App\Services\Reports\Report;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Concerns\ReadsReports;
use Tests\TestCase;

/** The BID's impact report (ADR 0060), counted by hand. */
class DistrictReportTest extends TestCase
{
    use PlacesMerchantsInTheDistrict, ReadsReports, RefreshDatabase;

    private District $district;

    /** July: 6 people of one employer at one shop. August: 3 more of another, and a second shop. September: 2 people. */
    protected function setUp(): void
    {
        parent::setUp();
        $place = $this->inTheDistrict();
        $this->district = District::findOrFail($place['district_id']);
        $this->travelTo($this->dc('2026-06-20 09:00'));
        $people = collect(['First Employer' => 8, 'Second Employer' => 4])->map(function (int $count, string $name) use ($place) {
            $employer = Employer::create(['name' => $name, 'monthly_allowance_cents' => 15000, 'staff_count' => 30, 'district_id' => $place['district_id']]);

            return Collection::times($count, fn ($n) => Employee::create(['employer_id' => $employer->id, 'display_name' => "Test Person{$n}"]));
        });
        [$old, $new] = [$this->shop('Old Cafe', 'cafe', '2026-06-20 09:00'), $this->shop('New Salon', 'salon', '2026-08-03 09:00')];
        foreach ($people as $of => $staff) {
            $this->travelTo($this->dc($of === 'First Employer' ? '2026-07-01 09:00' : '2026-08-01 09:00'));
            app(CreditLedger::class)->purchase($staff->first()->employer, 500000, "TEST-{$of}");
            $staff->each(fn (Employee $e) => app(CreditLedger::class)->allocate($e->employer, $e, 30000));
        }
        $staff = $people['First Employer'];
        $staff->take(6)->each(fn ($e, $n) => $this->pay($e, $old, 10000, '2026-07-'.(10 + $n)));
        $staff->take(6)->each(fn ($e, $n) => $this->pay($e, $old, 10000, '2026-08-'.(10 + $n)));
        $people['Second Employer']->take(3)->each(fn ($e, $n) => $this->pay($e, $new, 5000, '2026-08-'.(20 + $n)));
        $staff->take(2)->each(fn ($e) => $this->pay($e, $old, 1234, '2026-09-10'));
    }

    private function dc(string $at): Carbon
    {
        return Carbon::parse($at, 'America/New_York')->utc();
    }

    private function shop(string $name, string $category, string $live): Merchant
    {
        return Merchant::create(['name' => $name, 'category' => $category, 'address' => '1 Test St NW', ...$this->inTheDistrict(), 'live_at' => $this->dc($live)]);
    }

    private function pay(Employee $person, Merchant $shop, int $cents, string $day): void
    {
        $at = $this->dc($day.' 12:00');
        $sale = Redemption::create(['employee_id' => $person->id, 'merchant_id' => $shop->id, 'amount_cents' => $cents, 'status' => Redemption::STATUS_APPROVED, 'scored_by' => 'seed', 'created_at' => $at]);
        CreditLedgerEntry::create(['redemption_id' => $sale->id, 'employee_id' => $person->id, 'type' => CreditLedgerEntry::TYPE_REDEMPTION, 'amount_cents' => -$cents, 'description' => 'Synthetic test line', 'created_at' => $at]);
        app(CreditLedger::class)->creditMerchant($sale, $at);
    }

    private function report(string $key, string $at): Report
    {
        $reports = new DistrictReport($this->district, 'Example BID', $this->dc($at));

        return $reports->for(Period::pick($key, $reports->choices(), $this->dc($at)->setTimezone('America/New_York')), 'Test');
    }

    public function test_a_month_counted_by_hand(): void
    {
        $report = $this->report('2026-08', '2026-10-06 12:00');
        $figures = $this->figures($report);

        $this->assertSame(['Spending through Local Goods' => 75000, 'Payments' => 9], $figures['Spending']);
        $this->assertSame([2, 2, 9], array_values($figures['Who took part']));
        $this->assertStringContainsString('Out of 12 who had credits to spend (75%).', $this->notes($report));
        $this->assertSame(['Up $150.00 (25%)', '2, from 1', '9, from 6'], array_values($figures['Change from July 2026']));
        $this->assertSame(['New Salon' => 'Since August 3, 2026'], $figures['New shops']);
        $this->assertSame([], $figures['Spending by kind of shop'], 'Three people at the salon: no split');
        $this->assertSame(Measures::district($this->district)->spentCents($this->dc('2026-08-01'), $this->dc('2026-09-01')), $figures['Spending']['Spending through Local Goods']);
    }

    public function test_few_people_and_no_people(): void
    {
        $few = $this->figures($this->report('2026-09', '2026-10-06 12:00'));
        $this->assertNull($few['Spending']['Spending through Local Goods']);
        $this->assertSame([], $few['Change from August 2026']);
        $this->assertNull($few['Spending by month']['September 2026']);

        $none = $this->report('2026-10', '2026-11-06 12:00');
        $this->assertSame(0, $this->figures($none)['Spending']['Spending through Local Goods']);
        $this->assertStringContainsString('No spending this month.', $this->notes($none));
    }

    public function test_an_unfinished_month_is_so_far_and_totals_only(): void
    {
        $report = $this->report('2026-08', '2026-08-25 12:00');

        $this->assertStringStartsWith('So far, up to August 25, 2026, 12:00 PM', $report->status);
        $this->assertStringContainsString('Complete from September 5, 2026.', $report->status);
        $this->assertSame(['Spending', 'Who took part', 'Spending by month', 'New shops'], array_keys($this->figures($report)));
    }

    public function test_the_page_and_the_file_say_the_same_and_name_no_employer(): void
    {
        $this->travelTo($this->dc('2026-10-06 12:00'));
        $this->signIn(Role::BidAdmin);
        $page = $this->get('/bid-admin/reports?period=2026-08')->assertOk()->assertSee('New Salon')
            ->assertDontSee('First Employer')->assertDontSee('Second Employer')->assertDontSee('Test Person');
        $this->assertStringNotContainsStringIgnoringCase('fee', json_encode($this->report('2026-08', '2026-10-06 12:00')->csvRows()), 'Nothing about what Local Goods earned');

        $this->assertPageAndFileAgree($page, $this->get('/bid-admin/reports.csv?period=2026-08')->assertOk(), $this->report('2026-08', '2026-10-06 12:00'));
        $this->assertHonestWords($page);
    }
}
