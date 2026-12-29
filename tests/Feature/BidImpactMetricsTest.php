<?php

namespace Tests\Feature;

use App\Enums\DenialReason;
use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\BidImpactMetrics;
use App\Services\CreditLedger;
use App\Services\EmployerMetrics;
use App\Services\RedemptionReviewService;
use App\Services\RedemptionService;
use App\Services\Reports\Measures;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * The BID impact numbers come from the ledger alone and agree with every
 * employer/HR dashboard (ADR 0017).
 */
class BidImpactMetricsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-15 12:00', 'America/New_York'));
        $this->seed(DatabaseSeeder::class);
    }

    private function metrics(): array
    {
        return app(BidImpactMetrics::class)->for();
    }

    private function redeem(Employee $employee, string $merchant, int $cents, string $decision): Redemption
    {
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict($decision === 'hold' ? 91 : 5, $decision));

        return app(RedemptionService::class)->redeem($employee, Merchant::where('name', $merchant)->firstOrFail(), $cents);
    }

    /** A second, hand-built employer, so the rollup adds up more than one HR dashboard. */
    private function secondEmployer(): Employer
    {
        $first = Employer::orderBy('id')->firstOrFail();
        // In the same district: an employer with no district program spends nowhere (ADR 0047 step 3).
        $employer = Employer::create(['district_id' => $first->district_id, 'name' => 'Second Test Employer', 'monthly_allowance_cents' => 10000, 'staff_count' => 10]);
        $ledger = app(CreditLedger::class);
        $ledger->purchase($employer, 50000, 'TEST-1');
        foreach (['Test One', 'Test Two'] as $name) {
            $ledger->allocate($employer, Employee::create(['employer_id' => $employer->id, 'display_name' => $name]), 10000);
        }

        return $employer;
    }

    public function test_all_time_totals_equal_the_ledger(): void
    {
        $this->secondEmployer();
        $this->redeem(Employee::where('display_name', 'Test One')->sole(), 'Farragut Grind', 1250, 'clear');
        $this->redeem(Employee::orderBy('id')->firstOrFail(), 'Press Room Deli', 2000, 'hold');

        $earned = CreditLedgerEntry::where('type', CreditLedgerEntry::TYPE_MERCHANT_EARNED);
        $all = $this->metrics()['all_time'];

        // Net of completed refunds (ADR 0028): merchant_refunded lines are negative.
        $this->assertSame((int) (clone $earned)->sum('amount_cents') + (int) CreditLedgerEntry::where('type', CreditLedgerEntry::TYPE_MERCHANT_REFUNDED)->sum('amount_cents'), $all['spent_cents']);
        $this->assertSame((clone $earned)->count(), $all['visits']);
        $this->assertSame((clone $earned)->distinct()->count('merchant_id'), $all['merchants']);
        $this->assertSame(
            DB::table('credit_ledger_entries')->join('redemptions', 'redemptions.id', '=', 'credit_ledger_entries.redemption_id')
                ->where('type', CreditLedgerEntry::TYPE_MERCHANT_EARNED)->distinct()->count('redemptions.employee_id'),
            $all['employees'],
        );
        $this->assertSame(2, $all['employers']);
        $this->assertSame($all, app(BidImpactMetrics::class)->totals(), 'The landing page reads the same totals');
    }

    public function test_each_employer_has_the_figures_its_own_dashboard_shows(): void
    {
        $second = $this->secondEmployer();
        foreach (range(3, 6) as $n) {
            $person = Employee::create(['employer_id' => $second->id, 'display_name' => "Test Extra{$n}"]);
            app(CreditLedger::class)->allocate($second, $person, 5000);
            $this->redeem($person, 'Farragut Grind', 1000 + $n, 'clear');
        }
        $this->redeem(Employee::where('display_name', 'Test One')->sole(), 'Farragut Grind', 1250, 'clear');
        $this->redeem(Employee::where('display_name', 'Test Two')->sole(), 'Page & Quill Books', 1300, 'clear');

        $m = $this->metrics();

        $this->assertCount(2, $m['employers']);
        $this->assertSame($second->id, $m['employers'][1]['employer']->id);
        foreach ($m['employers'] as ['employer' => $employer, 'enrolled' => $enrolled, 'figures' => $figures]) {
            $hr = app(EmployerMetrics::class)->for($employer);
            $this->assertSame([$hr['enrolled'], $hr['redeemers'], $hr['visits'], $hr['businesses'], $hr['spent_cents']], [$enrolled, $figures['employees'], $figures['visits'], $figures['merchants'], $figures['spent_cents']]);
        }
        $this->assertSame($m['this_month']['spent_cents'], array_sum(array_column(array_column($m['employers'], 'figures'), 'spent_cents')));
    }

    /** Two people at the second employer: taking the first from the district's total would give them away, so neither is shown. */
    public function test_an_employer_with_too_few_people_cannot_be_worked_out_from_the_total(): void
    {
        $this->secondEmployer();
        $this->redeem(Employee::where('display_name', 'Test One')->sole(), 'Farragut Grind', 1250, 'clear');
        $this->redeem(Employee::where('display_name', 'Test Two')->sole(), 'Page & Quill Books', 3000, 'clear');

        $this->assertSame([null, null], array_column($this->metrics()['employers'], 'figures'));
    }

    /** Weeks with too few people are blank, and so is enough else that the shown ones never give them away. */
    public function test_a_shown_week_is_the_ledgers_week(): void
    {
        $shown = array_filter($this->metrics()['weeks'], fn ($week) => $week['enough']);

        $this->assertGreaterThan(3, count($shown));
        foreach ($shown as $week) {
            $this->assertSame(Measures::district()->spentCents($week['start'], $week['start']->copy()->addWeek()), $week['cents']);
        }
    }

    public function test_held_and_denied_redemptions_never_count(): void
    {
        $before = $this->metrics();
        $jordan = Employee::orderBy('id')->firstOrFail();
        $this->redeem($jordan, 'Press Room Deli', 2000, 'hold');
        $denied = $this->redeem($jordan, 'Press Room Deli', 3000, 'hold');
        app(RedemptionReviewService::class)->deny($denied, User::factory()->role(Role::BidAdmin)->create(), 'Test denial.', DenialReason::SuspectedAbuse);

        $after = $this->metrics();

        $this->assertSame($before['all_time'], $after['all_time']);
        $this->assertSame($before['this_month'], $after['this_month']);
        $this->assertSame([$before['held_count'] + 1, $before['held_cents'] + 2000], [$after['held_count'], $after['held_cents']]);
    }

    public function test_a_held_payment_counts_when_it_clears_so_a_week_that_is_over_never_changes(): void
    {
        $held = $this->redeem(Employee::orderBy('id')->firstOrFail(), 'Press Room Deli', 2000, 'hold');
        $week = EmployerMetrics::trendStart(now())->addWeeks(EmployerMetrics::TREND_WEEKS - 1);
        $spent = fn (int $after) => Measures::district()->spentCents($week->copy()->addWeeks($after), $week->copy()->addWeeks($after + 1));

        $this->travel(8)->days();
        [$before, $lastWeek, $thisWeek] = [$this->metrics(), $spent(0), $spent(1)];
        $this->assertSame([1, 2000], [$before['held_count'], $before['held_cents']], 'It still waits, however old');
        app(RedemptionReviewService::class)->approve($held, User::factory()->role(Role::BidAdmin)->create(), 'Receipt checked.');
        $this->assertSame($lastWeek, $spent(0), 'The week of the sale is over: unchanged');
        $this->assertSame($thisWeek + 2000, $spent(1));
    }

    public function test_the_recirculation_estimate_is_the_outside_rate_times_the_ledger_total(): void
    {
        $m = $this->metrics();

        $this->assertSame((int) round($m['all_time']['spent_cents'] * 0.523), $m['recirculation_cents']);
    }

    public function test_an_empty_ledger_gives_zeros_and_no_estimate(): void
    {
        foreach (['credit_ledger_entries', 'redemption_decisions', 'merchant_payouts', 'credit_allocations', 'credit_purchases', 'redemptions'] as $table) {
            DB::table($table)->delete();
        }

        $m = $this->metrics();

        $this->assertFalse($m['has_activity']);
        $this->assertSame(['spent_cents' => 0, 'visits' => 0, 'merchants' => 0, 'employees' => 0, 'employers' => 0], $m['all_time']);
        $this->assertSame($m['all_time'], $m['this_month']);
        $this->assertSame(0, array_sum(array_column($m['weeks'], 'cents')));
        $this->assertNull($m['recirculation_cents']);
    }
}
