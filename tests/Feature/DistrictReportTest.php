<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\Reports\DistrictReport;
use App\Services\Reports\Measures;
use App\Services\Reports\Period;
use App\Services\Reports\Report;
use App\Support\HonestyLabels;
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

    /** July: 6 people of one employer at one shop. August: 3 more, of two others, and a second shop. September: 2 people. */
    protected function setUp(): void
    {
        parent::setUp();
        $place = $this->inTheDistrict();
        $this->district = District::findOrFail($place['district_id']);
        $this->travelTo($this->dc('2026-06-20 09:00'));
        $people = collect(['First Employer' => 8, 'Second Employer' => 3, 'Third Employer' => 1])->map(function (int $count, string $name) use ($place) {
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
        $people['Second Employer']->take(2)->concat($people['Third Employer'])->values()->each(fn ($e, $n) => $this->pay($e, $new, 5000, '2026-08-'.(20 + $n)));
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
        $this->assertSame([2, 3, 9], array_values($figures['Who took part']));
        $this->assertStringContainsString('Out of 12 who had credits to spend (75%).', $this->notes($report));
        $this->assertSame(['Up $150.00 (25%)', '2, from 1', '9, from 6'], array_values($figures['Change from July 2026']));
        $this->assertSame(['New Salon' => 'Since August 3, 2026'], $figures['New shops']);
        $this->assertSame([], $figures['Spending by kind of shop'], 'Three people at the salon: no split');
        $this->assertSame(Measures::district($this->district)->spentCents($this->dc('2026-08-01'), $this->dc('2026-09-01')), $figures['Spending']['Spending through Local Goods']);
    }

    public function test_few_people_and_no_people(): void
    {
        $few = $this->figures($this->report('2026-09', '2026-10-06 12:00'));
        $this->assertSame([], $few['Spending']);
        $this->assertSame([], $few['Change from August 2026']);
        $this->assertNull($few['Spending by month']['September 2026']);

        $none = $this->report('2026-10', '2026-11-06 12:00');
        $this->assertSame([], $this->figures($none)['Spending']);
        $this->assertStringContainsString('Nobody spent, or fewer than 5 people did.', $this->notes($none), 'The same words as for a few people');
        $this->assertSame('No spending to show: nobody spent, or fewer than 5 people did.', $none->summary);
    }

    public function test_an_unfinished_month_is_so_far_and_totals_only(): void
    {
        $report = $this->report('2026-08', '2026-08-25 12:00');

        $this->assertStringStartsWith('So far, up to August 25, 2026, 12:00 PM', $report->status);
        $this->assertStringContainsString('Complete from September 5, 2026.', $report->status);
        $this->assertSame(['Spending', 'Who took part', 'Spending by month', 'New shops'], array_keys($this->figures($report)));
    }

    public function test_it_opens_with_a_title_a_summary_and_whose_it_is_not(): void
    {
        $august = $this->report('2026-08', '2026-10-06 12:00');
        $this->assertSame(['District report', '9 employees made 9 payments at 2 independent shops, spending $750.', 'Finished month.'], [$august->title, $august->summary, $august->status]);
        $this->assertStringEndsWith('spending $1,350, not counting September.', $this->report('2026-Q3', '2026-10-06 12:00')->summary);
        $this->assertStringContainsString('No earlier month to compare yet.', $this->notes($this->report('2026-07', '2026-10-06 12:00')));
        $this->assertStringContainsString('No earlier quarter to compare yet.', $this->notes($this->report('2026-Q3', '2026-10-06 12:00')));

        $this->district->forceFill(['is_demo' => true])->saveQuietly();
        $this->travelTo($this->dc('2026-10-06 12:00'));
        $this->signIn(Role::BidAdmin);
        $notice = 'Fictional demonstration. Not affiliated with or endorsed by the Golden Triangle BID.';
        $page = $this->get('/bid-admin/reports?period=2026-08')->assertOk()->assertSee($notice)->assertSee('Finished month.')->assertDontSee('Up to date:')->assertDontSee('Demo: fictional data');
        $this->assertSame(1, substr_count($page->getContent(), 'data-report-honesty'));
        $this->assertStringContainsString($notice, $this->get('/bid-admin/reports.csv?period=2026-08')->streamedContent());

        // A real district isn't a demonstration, and doesn't say so.
        $this->district->forceFill(['is_demo' => false])->saveQuietly();
        $this->assertSame(HonestyLabels::realLine(), HonestyLabels::reportNotice($this->district->fresh()));
    }

    /** Two employers: each knows its own part, so the report adds up only what their own reports may show. */
    public function test_with_fewer_than_three_employers_it_follows_the_employers_rules(): void
    {
        $third = Employer::where('name', 'Third Employer')->sole();
        Employee::where('employer_id', $third->id)->update(['employer_id' => Employer::where('name', 'Second Employer')->value('id')]);

        $august = $this->report('2026-08', '2026-10-06 12:00');
        $this->assertSame(['Spending through Local Goods' => 60000, 'Payments' => 6], $this->figures($august)['Spending'], 'Not the 3 people of the second employer');
        $this->assertStringContainsString('An employer is left out of any month when fewer than 5 of its people spent.', $this->notes($august));
        $this->assertSame([1, 1, 6], array_values($this->figures($august)['Who took part']));

        $early = $this->report('2026-08', '2026-09-04 12:00');
        $this->assertSame([], $this->figures($early)['Spending'], 'Only one group of 5 so far');
        $this->assertStringContainsString('while fewer than 3 employers take part', $early->status);
    }

    /** Three employers, but one HR admin runs two: they could take both parts away and read the third's (ADR 0062). */
    public function test_employers_with_a_shared_manager_count_as_one(): void
    {
        $employers = Employer::orderBy('id')->get();
        $live = $this->figures($this->report('2026-08', '2026-10-06 12:00'))['Spending'];
        $this->assertSame(75000, $live['Spending through Local Goods'], 'Three on their own: live');

        // One HR admin each, and one person who only works at two of them: still three.
        $employers->each(fn (Employer $e) => OrganizationMembership::ensure(User::factory()->create(), Role::EmployerAdmin, $e));
        $both = User::factory()->create();
        $employers->take(2)->each(fn (Employer $e) => OrganizationMembership::ensure($both, Role::Employee, $e));
        $this->assertSame($live, $this->figures($this->report('2026-08', '2026-10-06 12:00'))['Spending']);

        $employers->take(2)->each(fn (Employer $e) => OrganizationMembership::ensure($both, Role::EmployerAdmin, $e));
        $this->assertSame(['Spending through Local Goods' => 60000, 'Payments' => 6], $this->figures($this->report('2026-08', '2026-10-06 12:00'))['Spending'], 'The employers\' rules');
        $this->assertStringContainsString('employers with a shared manager count as one', $this->report('2026-08', '2026-09-04 12:00')->status);

        // Access that ended in August still counts for August, and not for a month after it.
        $ends = fn (string $at) => OrganizationMembership::where('user_id', $both->id)->where('organization_id', $employers[1]->id)->where('role', Role::EmployerAdmin->value)->update(['revoked_at' => $this->dc($at)]);
        $ends('2026-08-20 12:00');
        $this->assertSame(60000, $this->figures($this->report('2026-08', '2026-10-06 12:00'))['Spending']['Spending through Local Goods']);
        $ends('2026-07-31 12:00');
        $this->assertSame($live, $this->figures($this->report('2026-08', '2026-10-06 12:00'))['Spending']);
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
