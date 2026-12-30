<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\CreditLedger;
use App\Services\Reports\EmployerReport;
use App\Services\Reports\Period;
use App\Services\Reports\Report;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Concerns\ReadsReports;
use Tests\TestCase;

/** The employer's impact report (ADR 0060), counted by hand. */
class EmployerReportTest extends TestCase
{
    use PlacesMerchantsInTheDistrict, ReadsReports, RefreshDatabase;

    private Employer $employer;

    /** @var array<string, Merchant> */
    private array $shops;

    /** July: 6 people, a cafe and a salon. August: 6 at the cafe, 1 at the salon. September: 3 people. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->employer = Employer::create(['name' => 'Example Employer', 'monthly_allowance_cents' => 15000, 'staff_count' => 30, ...array_intersect_key($this->inTheDistrict(), ['district_id' => 1])]);
        foreach (['cafe', 'salon'] as $category) {
            $this->shops[$category] = Merchant::create(['name' => "Hidden Name {$category}", 'category' => $category, 'address' => '1 Test St NW', ...$this->inTheDistrict()]);
        }
        $people = collect(range(1, 10))->map(fn ($n) => Employee::create(['employer_id' => $this->employer->id, 'display_name' => "Test Person{$n}"]));
        $this->travelTo($this->dc('2026-07-01 09:00'));
        app(CreditLedger::class)->purchase($this->employer, 200000, 'TEST');
        foreach ($people as $person) {
            app(CreditLedger::class)->allocate($this->employer, $person, 15000);
        }
        foreach ([['07', 'cafe', 6, 1000], ['07', 'salon', 6, 500], ['08', 'cafe', 6, 2000], ['08', 'salon', 1, 700], ['09', 'cafe', 3, 1100]] as [$month, $shop, $spenders, $cents]) {
            foreach ($people->take($spenders) as $n => $person) {
                $this->pay($person, $this->shops[$shop], $cents, $this->dc("2026-{$month}-".(10 + $n).' 12:00'));
            }
        }
    }

    private function dc(string $at): Carbon
    {
        return Carbon::parse($at, 'America/New_York')->utc();
    }

    private function pay(Employee $person, Merchant $shop, int $cents, Carbon $at): void
    {
        $sale = Redemption::create(['employee_id' => $person->id, 'merchant_id' => $shop->id, 'amount_cents' => $cents, 'status' => Redemption::STATUS_APPROVED, 'scored_by' => 'seed', 'created_at' => $at]);
        CreditLedgerEntry::create(['redemption_id' => $sale->id, 'employee_id' => $person->id, 'type' => CreditLedgerEntry::TYPE_REDEMPTION, 'amount_cents' => -$cents, 'description' => 'Synthetic test line', 'created_at' => $at]);
        app(CreditLedger::class)->creditMerchant($sale, $at);
    }

    private function report(string $key, string $at): Report
    {
        $reports = new EmployerReport($this->employer, true, $this->dc($at));

        return $reports->for(Period::pick($key, $reports->choices(), $this->dc($at)->setTimezone('America/New_York')), 'Test');
    }

    public function test_a_month_counted_by_hand(): void
    {
        $figures = $this->figures($this->report('2026-08', '2026-10-06 12:00'));

        $this->assertSame(12700, $figures['Money at a glance']['Spending through Local Goods']);
        $this->assertSame([6, 7, 2], [$figures['Participation']['Employees who spent'], $figures['Participation']['Payments'], $figures['Participation']['Local shops used']]);
        $this->assertSame(['Up $37.00', '6, from 6'], array_values($figures['Change from July 2026']), 'No percentage from a month under $100');
        $this->assertSame([], $figures['Spending by kind of shop'], 'One person at the salon: the split would give them away');
        $this->assertSame(['July 2026' => 9000, 'August 2026' => 12700], $figures['Spending by month']);
    }

    public function test_a_quarter_adds_its_months_and_keeps_hidden_what_a_month_had_to_hide(): void
    {
        $report = $this->report('2026-Q3', '2026-10-06 12:00');
        $figures = $this->figures($report);

        $this->assertSame(9000 + 12700, $figures['Money at a glance']['Spending through Local Goods']);
        $this->assertStringContainsString('Leaves out September', $this->notes($report));
        $this->assertSame([], $figures['Spending by kind of shop']);
        $where = $figures['Where all your credits are, at the end of Q3 2026 (July to September)'];
        $this->assertSame(200000, $where['Credits bought, in all']);
        $this->assertSame(200000, $where['Spent, as far as it can be shown'] + $where['Still with employees, or not shown yet'] + $where['Not given out']);
        $this->assertSame(21700, $where['Spent, as far as it can be shown'], 'September stays inside "or not shown yet"');
    }

    public function test_a_month_opens_on_the_fifth_and_until_then_says_why(): void
    {
        $before = $this->report('2026-08', '2026-09-04 23:00');
        $this->assertNull($this->figures($before)['Money at a glance']['Spending through Local Goods'], 'Only one group of 5 so far');
        $this->assertStringContainsString("to help keep each person's spending private. Complete from September 5, 2026.", $before->status);
        $this->assertArrayNotHasKey('Spending by kind of shop', $this->figures($before));

        $after = $this->report('2026-08', '2026-09-05 00:00');
        $this->assertSame('Finished month.', $after->status);
        $this->assertSame(12700, $this->figures($after)['Money at a glance']['Spending through Local Goods']);
    }

    public function test_a_month_with_three_people_looks_the_same_as_one_with_none(): void
    {
        $three = $this->report('2026-09', '2026-11-06 12:00');
        $none = $this->report('2026-10', '2026-11-06 12:00');
        $words = fn (Report $r) => str_replace(['September', 'October', 'August'], 'Month', json_encode($r->sections));

        $this->assertNull($this->figures($three)['Money at a glance']['Spending through Local Goods']);
        $this->assertSame(array_map(fn ($s) => $s['type'], $three->sections), array_map(fn ($s) => $s['type'], $none->sections));
        $this->assertStringContainsString('nobody spent, or fewer than 5 people did.', $words($three));
        $this->assertStringContainsString('nobody spent, or fewer than 5 people did.', $words($none));
    }

    public function test_the_page_and_the_file_say_the_same_and_name_nobody(): void
    {
        $this->travelTo($this->dc('2026-10-06 12:00'));
        $this->signIn(Role::EmployerAdmin);
        $page = $this->get('/employer/reports?period=2026-08')->assertOk()->assertSee('Print or save as PDF')->assertDontSee('Hidden Name')->assertDontSee('Test Person');

        $this->assertPageAndFileAgree($page, $this->get('/employer/reports.csv?period=2026-08')->assertOk(), $this->report('2026-08', '2026-10-06 12:00'));
        $this->assertHonestWords($page);
    }

    public function test_it_opens_with_a_title_and_a_summary(): void
    {
        $august = $this->report('2026-08', '2026-10-06 12:00');
        $this->assertSame(['Employer report', '6 employees made 7 payments at 2 independent shops, spending $127.', 'Finished month.'], [$august->title, $august->summary, $august->status]);
        $this->assertSame('6 employees made 19 payments at 2 independent shops, spending $217, not counting September.', $this->report('2026-Q3', '2026-10-06 12:00')->summary);
        $this->assertStringContainsString('No earlier quarter to compare yet.', $this->notes($this->report('2026-Q3', '2026-10-06 12:00')));
        $this->assertStringNotContainsString('No earlier', $this->notes($this->report('2026-10', '2026-11-06 12:00')), 'There is one, with nothing to show');

        $this->travelTo($this->dc('2026-10-06 12:00'));
        $this->signIn(Role::EmployerAdmin);
        $this->employer->district->forceFill(['is_demo' => true])->saveQuietly();
        $this->get('/employer/reports')->assertOk()->assertSee('Fictional demonstration. Not affiliated with or endorsed by the Golden Triangle BID.')->assertDontSee('Demo: fictional data');
    }

    public function test_a_wrong_period_opens_the_newest_finished_month(): void
    {
        $this->travelTo($this->dc('2026-10-06 12:00'));
        $this->signIn(Role::EmployerAdmin);

        foreach (['', '?period=2019-01', '?period[]=x', '?period=<script>'] as $query) {
            $this->get('/employer/reports'.$query)->assertOk()->assertSee('<span data-report-period>September 2026</span>', false);
        }
    }
}
