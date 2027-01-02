<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Enums\Role;
use App\Enums\TaxCover;
use App\Models\CreditAllocation;
use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Services\CreditLedger;
use App\Services\EmployeeLeaving;
use App\Services\Payroll\PayrollCorrections;
use App\Services\Payroll\PayrollNumbers;
use App\Services\Payroll\PayrollPeriod;
use App\Services\Sandbox\Sandbox;
use App\Services\Sandbox\SandboxRoutes;
use App\Support\Money;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/**
 * The employer's payroll report: a CSV of credits actually given to each
 * employee in a date range (DC time, both days included), one row each, and of
 * the corrections recorded then (ADR 0065). Reads only; scoped to the
 * employer's own employees; judges can download it; inside a sandbox it reads
 * only that sandbox's file.
 */
class PayrollReportTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SeedsOnAFixedDate, UsesSandboxes;

    private function employer(): Employer
    {
        return Employer::orderBy('id')->firstOrFail();
    }

    /** @return list<list<string>> */
    private function csv(TestResponse $response): array
    {
        return array_map(str_getcsv(...), array_values(array_filter(explode("\n", $response->streamedContent()))));
    }

    /** Gives credits at an exact moment, through the real ledger. */
    private function giveAt(Employee $employee, int $cents, string $utc, ?TaxCover $cover = null): CreditAllocation
    {
        $employer = Employer::findOrFail($employee->employer_id);
        $ledger = app(CreditLedger::class);
        $ledger->purchase($employer, $cents, 'PAYROLL-TEST-'.bin2hex(random_bytes(3)), Carbon::parse($utc, 'UTC'));

        return $ledger->allocate($employer, $employee, $cents, Carbon::parse($utc, 'UTC'), Occasion::Recognition, taxCover: $cover);
    }

    private function allowanceCents(Carbon $from, Carbon $to, ?int $employeeId = null): int
    {
        return (int) CreditLedgerEntry::where('type', CreditLedgerEntry::TYPE_ALLOWANCE)
            ->whereIn('employee_id', $this->employer()->employees()->pluck('id'))
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->sum('amount_cents');
    }

    public function test_every_gift_is_one_row_and_together_they_match_the_ledger(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->signIn(Role::EmployerAdmin);

        $response = $this->get(route('employer.payroll.csv', ['from' => '2026-08-01', 'to' => '2026-10-31']))
            ->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('filename=local-goods-payroll-2026-08-01-to-2026-10-31.csv', $response->headers->get('content-disposition'));
        $rows = $this->csv($response);
        $this->assertSame(PayrollPeriod::HEADERS, array_shift($rows));

        $from = Carbon::parse('2026-08-01', 'America/New_York')->startOfDay();
        $to = Carbon::parse('2026-10-31', 'America/New_York')->endOfDay();
        $this->assertGreaterThan(0, $this->allowanceCents($from, $to), 'The seed gave credits in this range, so the check is not empty.');
        $this->assertSame(['Gift'], array_values(array_unique(array_column($rows, 0))), 'No total rows: an import could count them twice');
        $this->assertSame(array_unique(array_column($rows, 5)), array_column($rows, 5), 'Each gift once');
        foreach (collect($rows)->groupBy(3) as $number => $mine) {
            $this->assertSame($this->allowanceCents($from, $to, (int) ltrim($number, '#')), $mine->sum(fn ($r) => Money::toCents($r[8])), $number);
        }
        $this->assertSame($this->allowanceCents($from, $to), collect($rows)->sum(fn ($r) => Money::toCents($r[8])));
        // Its own column, on every row.
        $this->assertSame('Already given as credits', PayrollPeriod::HEADERS[9]);
        $this->assertSame(['Already given as credits. Add to taxable wages; don\'t pay this amount again in cash.'], array_values(array_unique(array_column($rows, 9))));
        $this->assertSame(['Not recorded'], array_values(array_unique(array_column($rows, 10))), 'Older gifts have no choice, and we never guess one');

        // Initials and numbers only, never a name.
        $this->assertStringNotContainsString(Employee::orderBy('id')->firstOrFail()->display_name, $response->streamedContent());
    }

    public function test_a_period_that_is_over_reads_the_same_after_later_corrections_and_nothing_runs_as_a_formula(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        Carbon::setTestNow('2026-11-14 12:00');
        $hr = $this->signIn(Role::EmployerAdmin);
        $ana = Employee::create(['employer_id' => $this->employer()->id, 'display_name' => '=Ana @Example']);
        $gift = $this->giveAt($ana, 5000, '2026-11-13 15:00:00', TaxCover::Employer);
        app(PayrollNumbers::class)->set($this->employer(), $ana, '00123', $hr);
        $file = fn (string $from, string $to) => $this->csv($this->get(route('employer.payroll.csv', ['from' => $from, 'to' => $to]))->assertOk());
        $before = $file('2026-11-13', '2026-11-13');
        $this->assertSame(['Gift', '00123', "'=.@.", $ana->publicNumber(), '2026-11-13', 'G-'.$gift->id, '2026-11-13', 'Recognition award', '50.00', PayrollPeriod::DONT_PAY_AGAIN,
            'Employer (gross-up)', PayrollPeriod::GROSS_UP, '', '', 'Estimate, not tax advice'], $before[1]);

        $corrections = app(PayrollCorrections::class);
        $change = $corrections->changeCover($this->employer(), $gift, TaxCover::Employee, $hr);
        $corrections->repaid($this->employer(), $gift, 1250, '2026-11-14', $hr);
        $corrections->cancel($this->employer(), $change, $hr);
        app(EmployeeLeaving::class)->left($ana, $hr);

        $this->assertSame($before, $file('2026-11-13', '2026-11-13'));
        [, $changed, $repaid, $cancelled] = $file('2026-11-14', '2026-11-14');
        $this->assertSame(['Correction', '00123', '', 'Employee', 'Who covers the tax changed: Employer (gross-up) to Employee', ''], [$changed[0], $changed[1], $changed[8], $changed[10], $changed[12], $changed[13]]);
        $this->assertStringContainsString("This replaces the tax instruction on gift G-{$gift->id}. The tax now comes out of the employee's regular pay", $changed[11]);
        $this->assertStringContainsString('If payroll already added extra pay for this gift, ask your payroll service how to correct it.', $changed[11]);
        $this->assertStringContainsString("This replaces the tax instruction on gift G-{$gift->id} again. The employer now covers the tax. ".PayrollPeriod::GROSS_UP, $cancelled[11]);
        $this->assertStringContainsString('If payroll already took this tax from their pay, ask your payroll service how to give it back.', $cancelled[11]);
        $this->assertStringContainsString('don\'t add them a second time', $changed[11]);
        $this->assertSame(['', '', '12.50'], [$repaid[8], $repaid[10], $repaid[13]]);
        $this->assertSame(['Employer (gross-up)', ''], [$cancelled[10], $cancelled[13]]);
        $this->assertStringStartsWith('Correction cancelled: Who covers the tax changed', $cancelled[12]);
        $this->assertStringNotContainsString('taxable wages', $changed[9], 'A correction gives no credits, so it never says to add any');
    }

    public function test_only_credits_given_count_not_credits_bought_and_not_yet_given(): void
    {
        $this->seedOnAFixedDate(); // On the 1st of a month the seed gives that day's allowances.
        $this->seed(DatabaseSeeder::class);
        $employer = $this->employer();
        $ledger = app(CreditLedger::class);
        // Bought and paid, never given; and a purchase still waiting for payment.
        $ledger->purchase($employer, 123400, 'PAYROLL-BOUGHT');
        $ledger->requestPurchase($employer, 56700, 'PAYROLL-PENDING');
        $this->signIn(Role::EmployerAdmin);

        $today = now()->setTimezone('America/New_York')->format('Y-m-d');
        $rows = $this->csv($this->get(route('employer.payroll.csv', ['from' => $today, 'to' => $today]))->assertOk());

        $this->assertSame([PayrollPeriod::HEADERS], $rows);
    }

    public function test_the_range_is_whole_days_in_dc_time(): void
    {
        $this->seedOnAFixedDate(); // Seeded history ends in October, so the test week is empty.
        $this->seed(DatabaseSeeder::class);
        Carbon::setTestNow('2026-11-14 12:00');
        $employee = $this->employer()->employees()->orderBy('id')->firstOrFail();
        // DC's clocks go back at 2am on Nov 1, 2026: Nov 1 starts at 04:00 UTC (EDT), Nov 8 at 05:00 UTC (EST).
        $this->giveAt($employee, 1100, '2026-11-01 03:59:59'); // Oct 31, 23:59:59 in DC: out
        $this->giveAt($employee, 2200, '2026-11-01 04:00:00'); // Nov 1, 00:00 in DC: in
        $this->giveAt($employee, 3300, '2026-11-08 04:59:59'); // Nov 7, 23:59:59 in DC: in (last day)
        $this->giveAt($employee, 4400, '2026-11-08 05:00:00'); // Nov 8, 00:00 in DC: out
        $this->signIn(Role::EmployerAdmin);

        $rows = $this->csv($this->get(route('employer.payroll.csv', ['from' => '2026-11-01', 'to' => '2026-11-07']))->assertOk());
        array_shift($rows);

        $this->assertSame([[$employee->publicNumber(), '2026-11-01', '22.00'], [$employee->publicNumber(), '2026-11-07', '33.00']],
            array_map(fn ($r) => [$r[3], $r[4], $r[8]], $rows), 'Nobody else was given credits in that week');
    }

    public function test_another_employers_employees_never_appear(): void
    {
        $this->seed(DatabaseSeeder::class);
        $other = Employer::create(['name' => 'Second Test Employer', 'monthly_allowance_cents' => 10000, 'staff_count' => 10]);
        $theirs = Employee::create(['employer_id' => $other->id, 'display_name' => 'Fictional Outsider']);
        $this->giveAt($theirs, 7700, '2026-11-03 15:00:00');
        $this->signIn(Role::EmployerAdmin);

        $rows = $this->csv($this->get(route('employer.payroll.csv', ['from' => '2026-11-03', 'to' => '2026-11-03']))->assertOk());

        $this->assertSame([PayrollPeriod::HEADERS], $rows);
    }

    public function test_bad_days_go_to_the_page_which_says_what_is_wrong_and_shows_this_month(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->signIn(Role::EmployerAdmin);
        $long = trim(str_repeat('2026-11-09 next tuesday ', 20));
        [$first, $last] = ['Enter the first day as a date.', 'Enter the last day as a date.'];

        foreach ([['2026-11-10', '2026-11-09', 'The last day must be on or after the first day.'], ['yesterday', '2026-11-09', $first], ['2026-11-09', $long, $last], [$long, $long, "{$first} {$last}"]] as [$from, $to, $says]) {
            $this->get(route('employer.payroll.csv', ['from' => $from, 'to' => $to]))->assertRedirect(route('employer.payroll-tax', ['from' => $from, 'to' => $to]));
            $this->get(route('employer.payroll-tax', ['from' => $from, 'to' => $to]))->assertOk()->assertSee($says.' Showing this month.');
        }
    }

    public function test_only_the_employer_and_judges_can_download_it_and_nothing_is_written(): void
    {
        $this->seed(DatabaseSeeder::class);
        $counts = fn () => [DB::table('credit_allocations')->count(), DB::table('credit_ledger_entries')->count(), DB::table('credit_purchases')->count()];
        $before = $counts();

        foreach ([Role::Employee, Role::Merchant, Role::BidAdmin] as $role) {
            $this->actingAs($this->signIn($role))->get(route('employer.payroll.csv'))->assertForbidden();
        }
        $this->actingAs($this->signIn(Role::Judge))->get(route('employer.payroll.csv'))->assertOk();
        $this->assertSame($before, $counts());

        $this->assertContains('throttle:30,1,employer.payroll.csv', app('router')->getRoutes()->getByName('employer.payroll.csv')->gatherMiddleware());
    }

    public function test_the_page_opens_on_this_month_in_dc_and_the_dashboard_links_to_it(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 03:00', 'UTC')); // Still Nov 30 in DC
        $this->seed(DatabaseSeeder::class);
        $this->signIn(Role::EmployerAdmin);

        $this->get('/employer')->assertOk()->assertSee('href="'.route('employer.payroll-tax').'"', false);
        $this->get(route('employer.payroll-tax'))->assertOk()
            ->assertSee(e(route('employer.payroll.csv', ['from' => '2026-11-01', 'to' => '2026-11-30'])), false)
            ->assertSee('value="2026-11-01"', false)->assertSee('value="2026-11-30"', false);
    }

    public function test_in_a_sandbox_it_reads_only_the_sandbox_and_writes_nothing_live(): void
    {
        $this->assertContains('employer.payroll.csv', SandboxRoutes::ALLOWED);
        $this->seed(DatabaseSeeder::class);
        $this->setUpSandboxes();
        // A live allocation the sandbox copy can't have: an employee that only exists live.
        $liveOnly = Employee::create(['employer_id' => $this->employer()->id, 'display_name' => 'Zed Quill']);
        $this->giveAt($liveOnly, 4321, now()->utc()->format('Y-m-d H:i:s'));

        $this->startSandbox();
        $employeeId = $this->insideSandbox(fn () => Employee::whereHas('user', fn ($q) => $q->where('email', 'employee@sandbox.invalid'))->value('id'));
        $this->sandboxPost(route('employer.purchases.store'), ['purchase_amount' => '500'])->assertSessionHasNoErrors();
        $this->sandboxPost(route('employer.allocations.store'), ['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => 'recognition', 'amount' => '87.65', 'employee_id' => $employeeId])
            ->assertSessionHasNoErrors();

        $writes = [];
        DB::listen(function (QueryExecuted $query) use (&$writes) {
            if ($query->connectionName !== Sandbox::CONNECTION && ! preg_match('/^\s*select\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $liveCounts = fn () => [DB::table('credit_allocations')->count(), DB::table('credit_ledger_entries')->count()];
        $before = $liveCounts();

        $today = now()->setTimezone('America/New_York')->format('Y-m-d');
        $response = $this->sandboxGet(route('employer.payroll.csv', ['from' => $today, 'to' => $today]))->assertOk();
        $rows = $this->csv($response);

        $sandboxGiven = $this->insideSandbox(fn () => (int) CreditLedgerEntry::where('type', CreditLedgerEntry::TYPE_ALLOWANCE)
            ->where('created_at', '>=', Carbon::parse($today, 'America/New_York')->startOfDay()->utc())->sum('amount_cents'));
        $this->assertGreaterThanOrEqual(8765, $sandboxGiven);
        $this->assertSame(PayrollPeriod::HEADERS, array_shift($rows));
        $this->assertSame($sandboxGiven, collect($rows)->sum(fn ($r) => Money::toCents($r[8])), 'Together they match the sandbox\'s ledger');
        $this->assertNotEmpty(array_filter($rows, fn ($r) => $r[8] === '87.65'), 'The credits given in the sandbox are in it');
        $this->assertEmpty(array_filter($rows, fn ($r) => $r[2] === 'Z.Q.' || $r[8] === '43.21'), 'Nothing from the live database');
        $this->assertSame([], $writes, 'The sandbox download wrote to the live database');
        $this->assertSame($before, $liveCounts());
    }
}
