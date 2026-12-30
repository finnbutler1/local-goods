<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Buildings\AllBuildings;
use App\Services\Buildings\ManagedBuildings;
use App\Services\CreditLedger;
use App\Services\Reports\EmployerReport;
use App\Services\Reports\Period;
use App\Services\Reports\Report;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\Concerns\MakesBuildings;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/** A building's report and the combined total (ADR 0062): the right figures, and only what each report shows. */
class BuildingReportTest extends TestCase
{
    use MakesBuildings, PlacesMerchantsInTheDistrict, RefreshDatabase;

    private User $manager;

    private Employer $large;

    private Employer $small;

    /** @var Collection<int, Merchant> */
    private Collection $shops;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo($this->dc('2026-09-01 09:00'));
        $this->manager = User::factory()->withoutMembership()->role(Role::EmployerAdmin)->create();
        $this->large = $this->makeBuilding('Example House', $this->inTheDistrict()['district_id'], 8, $this->manager);
        $this->small = $this->makeBuilding('Sample Court', $this->large->district_id, 4, $this->manager);
        $this->shops = collect(['cafe', 'retail'])->map(fn ($c, $i) => Merchant::create(['name' => "Example Shop {$i}", 'category' => $c, 'address' => "{$i} Test St NW", ...$this->inTheDistrict()]));
        foreach ([$this->large, $this->small] as $building) {
            app(CreditLedger::class)->purchase($building, 200000, 'TEST-'.$building->id);
            foreach ($building->employees as $i => $resident) {
                app(CreditLedger::class)->allocate($building, $resident, 10000, null, Occasion::MoveIn);
            }
        }
    }

    private function dc(string $at): Carbon
    {
        return Carbon::parse($at, 'America/New_York')->utc();
    }

    private function pay(Employee $person, Merchant $shop, int $cents, string $at): Redemption
    {
        $sale = Redemption::create(['employee_id' => $person->id, 'merchant_id' => $shop->id, 'amount_cents' => $cents, 'status' => Redemption::STATUS_APPROVED, 'scored_by' => 'seed', 'created_at' => $this->dc($at)]);
        CreditLedgerEntry::create(['redemption_id' => $sale->id, 'employee_id' => $person->id, 'type' => CreditLedgerEntry::TYPE_REDEMPTION, 'amount_cents' => -$cents, 'description' => 'Synthetic test line', 'created_at' => $this->dc($at)]);
        app(CreditLedger::class)->creditMerchant($sale, $this->dc($at));

        return $sale;
    }

    /** Everyone in $building pays $cents at the cafe in September, one each day from the 10th. */
    private function september(Employer $building, int $cents, int $people = 99): void
    {
        foreach ($building->employees()->orderBy('id')->get()->take($people) as $i => $resident) {
            $this->pay($resident, $this->shops[0], $cents, sprintf('2026-09-%02d 12:00', 10 + $i));
        }
    }

    private function report(Employer $building, string $period = '2026-09'): Report
    {
        $reports = new EmployerReport($building->fresh(), true);

        return $reports->for(collect($reports->choices())->first(fn (Period $p) => $p->key === $period), 'Test');
    }

    private function figure(Report $report, string $label): int|string|null
    {
        return collect($report->sections)->flatMap(fn (array $s) => $s['lines'])->firstWhere('label', $label)['value'] ?? null;
    }

    private function asManagerOf(Employer $building): self
    {
        $this->actingAsWithoutMembership($this->manager)->post(route('choose.store'), ['membership_id' => OrganizationMembership::where('user_id', $this->manager->id)->where('organization_id', $building->id)->value('id')]);

        return $this;
    }

    private function together(string $period = '2026-09'): array
    {
        $all = new AllBuildings(ManagedBuildings::of($this->manager));

        return $all->for(collect($all->choices())->first(fn (Period $p) => $p->key === $period));
    }

    public function test_the_report_has_the_buildings_figures_in_its_own_words(): void
    {
        $this->september($this->large, 1000);
        app(CreditLedger::class)->payout($this->shops[0], 8000, MerchantPayout::STATUS_SIMULATED, $this->dc('2026-09-30 20:00'));
        app(CreditLedger::class)->allocate($this->large, $this->large->employees()->firstOrFail(), 7500, $this->dc('2026-09-15 09:00'), Occasion::Renewal);
        $this->travelTo($this->dc('2026-10-05 09:00'));

        $report = $this->report($this->large);
        $this->assertSame('Building report', $report->title);
        $this->assertSame(200000, $this->figure($report, 'Credits bought'));
        $this->assertSame(87500, $this->figure($report, 'Given to residents'));
        $this->assertSame(8000, $this->figure($report, 'Spending through Local Goods'));
        $this->assertSame(8000, $this->figure($report, 'Paid to shops'));
        $this->assertSame(8, $this->figure($report, 'Residents who spent'));
        $this->assertSame(80000, $this->figure($report, 'Move-in welcome'));
        $this->assertSame(7500, $this->figure($report, 'Lease renewal'));
        $this->assertStringContainsString('nobody can say which gift paid for what', json_encode($report->sections, JSON_UNESCAPED_SLASHES));
        $this->assertStringContainsString('8 residents made 8 payments', $report->summary);
        $this->assertStringNotContainsStringIgnoringCase('employee', json_encode($report->sections).$report->summary.$report->status);
    }

    public function test_an_employers_report_has_none_of_the_buildings_figures(): void
    {
        $employer = Employer::create(['name' => 'Example Employer', 'monthly_allowance_cents' => 1000, 'district_id' => $this->large->district_id]);
        app(CreditLedger::class)->purchase($employer, 10000, 'TEST-E');
        $this->travelTo($this->dc('2026-10-05 09:00'));
        $report = $this->report($employer);
        $this->assertSame('Employer report', $report->title);
        $this->assertStringNotContainsString('Paid to shops', json_encode($report->sections));
        $this->assertStringNotContainsString('by occasion', json_encode($report->sections));
    }

    public function test_paid_to_shops_is_fixed_on_the_fifth_and_waits_until_then(): void
    {
        $this->september($this->large, 1000);
        $this->travelTo($this->dc('2026-10-04 09:00'));
        $this->assertNull($this->figure($this->report($this->large), 'Paid to shops'));

        $this->travelTo($this->dc('2026-10-05 09:00'));
        $this->assertSame(0, $this->figure($this->report($this->large), 'Paid to shops'), 'Nothing was paid by the 5th');
        app(CreditLedger::class)->payout($this->shops[0], 8000, MerchantPayout::STATUS_SIMULATED);
        $this->travelTo($this->dc('2026-10-20 09:00'));
        $this->assertSame(0, $this->figure($this->report($this->large), 'Paid to shops'), 'A later payout never changes it');
    }

    public function test_paid_to_shops_is_hidden_when_either_part_is_a_few_people(): void
    {
        // A lump pays the oldest sales first: 6 of 8 people, so the other two would be known by taking it away.
        $this->september($this->large, 1000);
        app(CreditLedger::class)->payout($this->shops[0], 6000, MerchantPayout::STATUS_SIMULATED, $this->dc('2026-09-30 20:00'));
        $this->travelTo($this->dc('2026-10-05 09:00'));
        $report = $this->report($this->large);
        $this->assertSame(8000, $this->figure($report, 'Spending through Local Goods'));
        $this->assertNull($this->figure($report, 'Paid to shops'));
        $this->assertSame(['Example House'], $this->together()['paid_left_out']);
    }

    public function test_paid_to_shops_shows_when_both_parts_are_enough_people(): void
    {
        foreach (range(1, 4) as $n) {
            $resident = Employee::create(['employer_id' => $this->large->id, 'display_name' => "Later Resident{$n}"]);
            app(CreditLedger::class)->allocate($this->large, $resident, 10000);
        }
        $this->september($this->large, 1000);   // 12 people
        app(CreditLedger::class)->payout($this->shops[0], 7000, MerchantPayout::STATUS_SIMULATED, $this->dc('2026-09-30 20:00'));
        $this->travelTo($this->dc('2026-10-05 09:00'));
        $this->assertSame(7000, $this->figure($this->report($this->large), 'Paid to shops'));
    }

    public function test_the_total_adds_only_what_each_report_shows_and_names_the_one_left_out(): void
    {
        $this->september($this->large, 1000);
        $this->september($this->small, 777);   // 4 people: hidden
        $this->travelTo($this->dc('2026-10-05 09:00'));

        $all = $this->together();
        $this->assertSame(8000, $all['total']['spent']);
        $this->assertSame(['Sample Court'], $all['left_out']);
        $this->assertSame('100% (8 of 8)', $all['total']['share'], 'Never out of the residents of a building that is left out');
        $this->assertSame(400000, $all['total']['bought']);

        // Each column is that building's own report.
        foreach ([$this->large, $this->small] as $building) {
            $report = $this->report($building);
            $values = collect($all['buildings'])->firstWhere('name', $building->name)['values'];
            foreach (['bought' => 'Credits bought', 'given' => 'Given to residents', 'spent' => 'Spending through Local Goods', 'paid' => 'Paid to shops', 'spenders' => 'Residents who spent', 'remaining' => 'Still with residents, or not shown yet', 'not_given' => 'Not given out'] as $key => $label) {
                $this->assertSame($this->figure($report, $label), $values[$key], "{$building->name}: {$label}");
            }
        }

        $this->actingAsWithoutMembership($this->manager);
        $this->post(route('choose.store'), ['membership_id' => OrganizationMembership::where('user_id', $this->manager->id)->orderBy('id')->value('id')]);
        foreach (['/building/all?period=2026-09', '/building/all.csv?period=2026-09'] as $uri) {
            $response = $this->get($uri)->assertOk();
            $body = str_contains($uri, '.csv') ? $response->streamedContent() : $response->getContent();
            $this->assertStringContainsString('Sample Court', $body);
            $this->assertStringNotContainsString('31.08', $body);   // 4 × $7.77
            $this->assertStringNotContainsString('111.08', $body);  // both together
        }
        $this->get('/building/all?period=2026-09')->assertSee('What residents spent leaves out Sample Court, in the total too.')->assertSee('what one neighbor bought');
    }

    public function test_a_quarter_says_which_month_of_which_building_is_left_out(): void
    {
        $this->september($this->large, 1000);
        $this->pay($this->large->employees()->firstOrFail(), $this->shops[1], 333, '2026-08-20 12:00');
        $this->travelTo($this->dc('2026-10-05 09:00'));
        $this->assertContains('Example House in August', $this->together('2026-Q3')['left_out']);
    }

    public function test_the_small_buildings_report_says_why_in_one_friendly_sentence(): void
    {
        $this->september($this->small, 777);
        $this->travelTo($this->dc('2026-10-05 09:00'));
        $report = $this->report($this->small);
        $this->assertNull($this->figure($report, 'Spending through Local Goods'));
        $this->assertStringContainsString(EmployerReport::SMALL_BUILDING, json_encode($report->sections, JSON_UNESCAPED_SLASHES));
    }

    public function test_a_hidden_total_is_not_shown_and_never_zero_dollars(): void
    {
        $this->september($this->small, 777);
        $this->travelTo($this->dc('2026-10-05 09:00'));
        $label = 'Spent, as far as it can be shown';
        $report = $this->report($this->small);
        $this->assertNull($this->figure($report, $label));
        $line = collect($report->csvRows())->first(fn (array $row) => in_array($label, $row, true));
        $this->assertContains('Not shown', $line);
        $this->assertStringNotContainsString('$0.00', implode(' ', $line));

        $html = $this->asManagerOf($this->small)->get('/building/reports')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~'.preg_quote($label, '~').'</dt>\s*<dd class="tabular sm:text-right">Not shown</dd>~', $html);
        $this->assertStringNotContainsString('data-latest-month="shown"', $this->get('/building')->getContent());
    }

    public function test_the_home_opens_with_the_reports_own_figures_in_one_sentence(): void
    {
        $this->september($this->large, 1000);
        $latest = fn (Employer $b) => (new EmployerReport($b->fresh(), true))->latestMonth();
        $this->travelTo($this->dc('2026-09-28 09:00'));
        $this->assertNull($latest($this->large), 'No month is finished yet');

        $this->travelTo($this->dc('2026-10-04 09:00'));
        $this->assertNull($latest($this->large), 'September opens on the 5th, on the live site');

        $this->travelTo($this->dc('2026-10-05 09:00'));
        $this->assertSame('In September 2026, 8 of 8 residents spent $80 at 1 independent shop.', $latest($this->large)['text']);
        $this->assertSame('There is no spending figure for September 2026. '.EmployerReport::SMALL_BUILDING, $latest($this->small)['text']);
        $this->asManagerOf($this->large)->get('/building')->assertOk()->assertSee('8 of 8 residents spent $80')
            ->assertSee('href="'.route('building.reports', ['period' => '2026-09']).'"', false);
    }

    public function test_a_buildings_report_has_one_heading_and_an_employers_keeps_its_page(): void
    {
        $this->travelTo($this->dc('2026-10-05 09:00'));
        $html = $this->asManagerOf($this->large)->get('/building/reports')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertMatchesRegularExpression('~<h1 id="report-title"[^>]*>Building report</h1>~', $html);
        $this->assertStringNotContainsString('What your credits did', $html);
        $this->assertSame([], AccessibilityAudit::problems($html));
    }
}
