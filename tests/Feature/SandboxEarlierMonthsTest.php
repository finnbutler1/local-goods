<?php

namespace Tests\Feature;

use App\Models\CreditPurchase;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\EmployerTermsAcceptance;
use App\Services\Reports\Measures;
use App\Services\Sandbox\SandboxRoutes;
use App\Services\Solvency\SolvencyCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/** "Try it yourself" has four earlier months that look like a real program (ADR 0060), and never stops at the employer terms. */
class SandboxEarlierMonthsTest extends TestCase
{
    use RefreshDatabase, UsesSandboxes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandboxes();
        $this->startSandbox();
    }

    public function test_70_to_85_percent_take_part_and_some_credits_are_left_over(): void
    {
        $months = $this->insideSandbox(function () {
            $employer = Employer::orderBy('id')->firstOrFail();
            $first = Carbon::parse((string) DB::table('credit_allocations')->where('employer_id', $employer->id)->min('allocated_at'), 'UTC')->setTimezone('America/New_York')->startOfMonth();

            return array_map(function (int $n) use ($employer, $first) {
                [$from, $to] = [$first->copy()->addMonths($n), $first->copy()->addMonths($n + 1)];
                $rows = Measures::employer($employer)->spending($from, $to);
                $given = DB::table('credit_allocations')->where('employer_id', $employer->id)->where('allocated_at', '>=', $from->copy()->utc())->where('allocated_at', '<', $to->copy()->utc());

                return ['percent' => 100 * $rows->pluck('employee_id')->unique()->count() / $given->clone()->distinct()->count('employee_id'),
                    'spent' => (int) $rows->sum('cents'), 'given' => (int) $given->sum('amount_cents')];
            }, range(0, 5));
        });

        foreach (array_slice($months, 0, 4) as $month) {
            $this->assertGreaterThanOrEqual(70, $month['percent']);
            $this->assertLessThanOrEqual(85, $month['percent']);
            $this->assertLessThan(0.85 * $month['given'], $month['spent'], 'Some credits are left over');
        }
        $this->assertCount(4, array_unique(array_map(fn ($m) => round($m['percent']), array_slice($months, 0, 4))), 'A little different each month');
        // The demo seed's own months, where everyone given credits spends: with the people who joined later, never 100%.
        $this->assertLessThanOrEqual(85, $months[4]['percent'], 'Its first month, which starts part way');
        $this->assertGreaterThanOrEqual(70, $months[5]['percent']);
        $this->assertLessThanOrEqual(85, $months[5]['percent']);
        $this->assertLessThan(2 * $months[3]['spent'], $months[5]['spent'], 'No jump where they begin');
        $this->assertTrue($this->insideSandbox(fn () => app(SolvencyCheck::class)->history()->passed()));
        $this->assertSame(0, $this->insideSandbox(fn () => Employee::get()->filter(fn (Employee $e) => $e->balanceCents() < 0)->count()));
    }

    public function test_every_report_says_its_people_are_fictional(): void
    {
        foreach (['employer' => 'employer.reports', 'bid_admin' => 'bid-admin.reports', 'merchant' => 'merchant.reports'] as $role => $route) {
            $this->sandboxPost(route('sandbox.role'), ['role' => $role]);
            $this->sandboxGet(route($route))->assertOk()->assertSee('Fictional demonstration. Not affiliated with or endorsed by the Golden Triangle BID. Every person, shop and payment is made up: no real money.');
            $this->assertStringContainsString('Fictional demonstration. Not affiliated with or endorsed by the Golden Triangle BID. Every person, shop and payment is made up: no real money.', $this->sandboxGet(route($route.'.csv'))->assertOk()->streamedContent());
        }
    }

    public function test_the_sandbox_employer_buys_and_gives_without_accepting_terms(): void
    {
        $this->sandboxGet(route('employer.dashboard'))->assertOk()->assertDontSee('Accept the employer terms')->assertDontSee('The employer terms changed');
        $bought = $this->insideSandbox(fn () => CreditPurchase::count());
        $this->sandboxPost(route('employer.purchases.store'), ['purchase_amount' => '100'])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame($bought + 1, $this->insideSandbox(fn () => CreditPurchase::count()));

        $jordan = $this->insideSandbox(fn () => Employee::whereHas('user', fn ($q) => $q->where('email', SandboxRoutes::email('employee')))->sole());
        $before = $this->insideSandbox(fn () => $jordan->balanceCents());
        $this->sandboxPost(route('employer.allocations.store'), ['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => 'recognition', 'amount' => '10', 'employee_id' => $jordan->id])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame($before + 1000, $this->insideSandbox(fn () => $jordan->fresh()->balanceCents()));
        $this->assertSame(0, $this->insideSandbox(fn () => EmployerTermsAcceptance::count()));
    }
}
