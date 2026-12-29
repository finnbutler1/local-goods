<?php

namespace Tests\Feature;

use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\CreditLedger;
use App\Services\Reports\EmployerSpending;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/** When an employer's figures may move (ADR 0060): never by fewer than 5 people's payments, not even when the month closes. */
class EmployerSpendingTest extends TestCase
{
    use PlacesMerchantsInTheDistrict, RefreshDatabase, UsesSandboxes;

    private function dc(string $at): Carbon
    {
        return Carbon::parse($at, 'America/New_York')->utc();
    }

    /** @return array{0: Employer, 1: Collection<int, Employee>, 2: Merchant} */
    private function world(int $people = 12): array
    {
        $employer = Employer::create(['district_id' => $this->inTheDistrict()['district_id'], 'name' => 'Example Employer', 'monthly_allowance_cents' => 15000, 'staff_count' => 30]);

        return [
            $employer,
            Collection::times($people, fn ($n) => Employee::create(['employer_id' => $employer->id, 'display_name' => "Test Person{$n}"])),
            Merchant::create(['name' => 'Example Cafe', 'category' => 'cafe', 'address' => '1 Test St NW', ...$this->inTheDistrict()]),
        ];
    }

    private function pay(Employee $person, Merchant $shop, int $cents, Carbon $at): Redemption
    {
        $sale = Redemption::create(['employee_id' => $person->id, 'merchant_id' => $shop->id, 'amount_cents' => $cents, 'status' => Redemption::STATUS_APPROVED, 'scored_by' => 'seed', 'created_at' => $at]);
        app(CreditLedger::class)->creditMerchant($sale, $at);

        return $sale;
    }

    private function refund(Redemption $sale, int $cents, Carbon $datedAt): void
    {
        CreditLedgerEntry::create(['merchant_id' => $sale->merchant_id, 'redemption_id' => $sale->id, 'type' => CreditLedgerEntry::TYPE_MERCHANT_REFUNDED, 'amount_cents' => -$cents, 'description' => 'Synthetic test line', 'created_at' => $datedAt]);
    }

    public function test_every_reading_of_a_month_moves_by_five_people_or_not_at_all_and_so_does_the_last(): void
    {
        [$employer, $people, $shop] = $this->world();
        $random = new Randomizer(new Mt19937(4));
        $moves = 0;

        foreach (['2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08'] as $i => $month) {
            // Busy months and quiet ones; the last days always belong to one person alone.
            $chance = [3, 1, 2, 3, 1, 2][$i];
            foreach (range(1, 26) as $day) {
                foreach ($chance === 0 ? [] : range(1, $random->getInt(1, $chance)) as $ignored) {
                    $sales[] = $this->pay($people[$random->getInt(0, 11)], $shop, $random->getInt(500, 5000), $this->dc(sprintf('%s-%02d 12:00', $month, $day)));
                }
            }
            $this->pay($people[0], $shop, 7777, $this->dc($month.'-27 12:00'));
        }

        foreach (['2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08'] as $month) {
            $before = [];
            for ($day = Carbon::parse($month.'-01 09:00', 'America/New_York'), $end = $day->copy()->addMonth()->day(6); $day->lte($end); $day->addDay()) {
                $rows = (new EmployerSpending($employer, $day))->month(Carbon::parse($month.'-15', 'America/New_York'))['rows'];
                $now = $rows->pluck('employee_id', 'line_id')->all();
                $this->assertSame([], array_diff_key($before, $now), 'Nothing read before is taken out');
                $new = array_diff_key($now, $before);
                if ($new !== []) {
                    $this->assertGreaterThanOrEqual(5, count(array_unique($new)), "{$month}, read on {$day->toDateString()}");
                    $moves++;
                }
                $before = $now;
            }
            $all = CreditLedgerEntry::where('type', CreditLedgerEntry::TYPE_MERCHANT_EARNED)->whereBetween('created_at', [$this->dc($month.'-01'), $this->dc($month.'-28')])->count();
            $this->assertCount($all, $before, "{$month} is complete once it opens");
        }
        $this->assertGreaterThan(10, $moves);
    }

    public function test_a_refund_stripe_dates_back_never_changes_what_was_already_read(): void
    {
        [$employer, $people, $shop] = $this->world();
        foreach (range(0, 9) as $n) {
            $sale = $this->pay($people[$n], $shop, 1000 + $n, $this->dc($n < 5 ? '2026-07-06 12:00' : '2026-07-13 12:00'));
        }
        $read = fn (string $at) => (new EmployerSpending($employer, $this->dc($at)))->month($this->dc('2026-07-15'));
        $total = (int) $read('2026-07-14 09:00')['rows']->sum('cents');
        $this->assertSame(5010, $total);

        // Written on the 14th, dated the 6th by Stripe: inside the days already read.
        $this->refund($sale, 400, $this->dc('2026-07-06 18:00'));
        $this->assertSame($total, (int) $read('2026-07-14 10:00')['rows']->sum('cents'));
        $this->assertSame(10045 - 400, (int) $read('2026-08-05 09:00')['rows']->sum('cents'), 'It is in the complete month');

        // One that arrives after the month opened counts in the month it arrived.
        $this->pay($people[0], $shop, 100, $this->dc('2026-08-10 12:00'));
        $this->refund($sale, 300, $this->dc('2026-07-31 18:00'));
        $this->assertSame(10045 - 400, (int) $read('2026-08-11 09:00')['rows']->sum('cents'));
        $this->assertSame(-300, (int) (new EmployerSpending($employer, $this->dc('2026-08-11 09:00')))->earlier($this->dc('2026-09-01'))->where('month', '2026-08')->where('refund', true)->sum('cents'));
    }

    public function test_a_finished_month_with_four_people_never_shows(): void
    {
        [$employer, $people, $shop] = $this->world();
        foreach (range(0, 3) as $n) {
            $this->pay($people[$n], $shop, 1000, $this->dc('2026-07-06 12:00'));
        }
        $month = (new EmployerSpending($employer, $this->dc('2026-08-20')))->month($this->dc('2026-07-15'));

        $this->assertSame([0, null, true], [$month['rows']->count(), $month['through'], $month['complete']]);
    }

    /** "Try it yourself": a payment shows at once, with a note. Its people are fictional. */
    public function test_a_sandbox_shows_a_payment_right_away_and_says_the_real_site_does_not(): void
    {
        $this->setUpSandboxes();
        $this->startSandbox();
        $spent = fn () => $this->insideSandbox(fn () => (int) (new EmployerSpending(Employer::orderBy('id')->first()))->month(now())['rows']->sum('cents'));
        $before = $spent();
        $this->insideSandbox(fn () => $this->pay(Employee::orderBy('id')->first(), Merchant::orderBy('id')->first(), 1234, now()));

        $this->assertSame($before + 1234, $spent());
        $this->sandboxGet(route('employer.dashboard'))->assertOk()
            ->assertSee('Updated right away, because this is a demo with fictional people.')
            ->assertSee('On the real site this updates at most once a day');
    }
}
