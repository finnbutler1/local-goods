<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\EmployeeGroup;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\EmployeeGroups;
use App\Services\EmployeeLeaving;
use App\Services\EmployerMetrics;
use App\Services\Reports\DistrictReport;
use App\Services\Reports\EmployerReport;
use App\Services\Reports\EmployerSpending;
use App\Services\Reports\Measures;
use App\Services\Reports\Period;
use App\Services\Reports\SmallGroups;
use App\Support\MerchantGroups;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Concerns\SweepsPages;
use Tests\TestCase;

/**
 * A nosy HR admin (ADR 0060, Finn's condition). For six months they open every
 * page and file they can, at each month's end and on the 5th, and keep every
 * amount they see. Then they try each amount, and every sum and difference of
 * two, against what each person really spent: one payment, a week, a month, a
 * quarter, in all, by kind of business, or left in their wallet. A match fails.
 *
 * Amounts are huge and random, so a match is never chance. A new page or file
 * for HR is covered by itself (SweepsPages); one that takes a date range goes
 * in look().
 *
 * In a second test they reload everything after every single payment for a
 * month, while HR also buys and gives credits, a payment is sent back to the
 * employer and a shop gives a refund (Finn, 2026-12-29).
 */
class NosyHrAdminTest extends TestCase
{
    use PlacesMerchantsInTheDistrict, RefreshDatabase, SweepsPages;

    private const PEOPLE = 12;

    private Employer $employer;

    /** @var array<int, true> every amount seen, in cents */
    private array $seen = [];

    /** How many different spending totals the pages gave them: 0 would mean this test looks at nothing. */
    private int $totals = 0;

    /** Another employer in the district, whose people the HR admin is curious about; null = their own. */
    private ?Employer $other = null;

    /** @var list<string>|null the pages and files that open for HR */
    private ?array $open = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo($this->dc('2026-06-30 12:00'));
        $this->employer = Employer::create(['name' => 'Example Employer', 'monthly_allowance_cents' => 15000, 'staff_count' => 30, ...array_intersect_key($this->inTheDistrict(), ['district_id' => 1])]);
        foreach (range(1, self::PEOPLE) as $n) {
            Employee::create(['employer_id' => $this->employer->id, 'display_name' => "Test Person{$n}"]);
        }
        foreach (['cafe', 'restaurant', 'retail', 'salon', 'fitness', 'retail'] as $i => $category) {
            Merchant::create(['name' => "Example Shop {$i}", 'category' => $category, 'address' => "{$i} Test St NW", ...$this->inTheDistrict()]);
        }
    }

    private function dc(string $at): Carbon
    {
        return Carbon::parse($at, 'America/New_York')->utc();
    }

    /** One month: everyone gets credits, then some of them spend. */
    private function month(string $month, int $spenders, Randomizer $random): void
    {
        $people = Employee::where('employer_id', $this->employer->id)->orderBy('id')->get();
        [$gyms, $shops] = Merchant::orderBy('id')->get()->partition(fn (Merchant $m) => $m->category === 'fitness');
        $shops = $shops->values();
        $this->travelTo($this->dc("{$month}-01 09:00"));
        foreach (['A', 'B'] as $half) {
            app(CreditLedger::class)->purchase($this->employer, 20_000_000_00, "TEST-{$month}-{$half}"); // two: MySQL's amounts stop at about $21 million
        }
        $this->everyoneBack(User::factory()->create());
        foreach ($people as $person) {
            app(CreditLedger::class)->allocate($this->employer, $person, $random->getInt(2_000_000_00, 3_000_000_00));
        }

        foreach ($people->take($spenders) as $person) {
            foreach (range(1, $random->getInt(3, 6)) as $ignored) {
                $this->pay($person, $shops[$random->getInt(0, $shops->count() - 1)], $random->getInt(1_000_00, 250_000_00), $this->dc(sprintf('%s-%02d %02d:15', $month, $random->getInt(1, 27), $random->getInt(8, 20))));
            }
        }
        // Always one person alone at the only gym: that kind must never be shown, nor be the only one left out.
        $this->pay($people->first(), $gyms->first(), $random->getInt(1_000_00, 400_000_00), $this->dc("{$month}-14 12:00"));
    }

    private function pay(Employee $person, Merchant $shop, int $cents, Carbon $at): Redemption
    {
        $redemption = Redemption::create(['employee_id' => $person->id, 'merchant_id' => $shop->id, 'amount_cents' => $cents, 'status' => Redemption::STATUS_APPROVED, 'scored_by' => 'seed', 'created_at' => $at]);
        CreditLedgerEntry::create(['redemption_id' => $redemption->id, 'employee_id' => $person->id, 'type' => CreditLedgerEntry::TYPE_REDEMPTION, 'amount_cents' => -$cents, 'description' => 'Synthetic test line', 'created_at' => $at]);
        app(CreditLedger::class)->creditMerchant($redemption, $at);

        return $redemption;
    }

    /**
     * Groups of 1, 2, 3 and 4 (ADR 0061), people moved at random between looks,
     * someone marked as left and back: a group of one with a figure beside it
     * would be that person's spending.
     */
    private function regroup(Randomizer $random, ?Employee $alone = null): void
    {
        $hr = User::factory()->create();
        $groups = app(EmployeeGroups::class);
        if (EmployeeGroup::count() === 0) {
            foreach (range(1, 4) as $size) {
                $groups->add($this->employer, "Fake group {$size}", $size * 1000, $hr);
            }
        }
        $this->everyoneBack($hr);
        $ids = $random->shuffleArray(Employee::where('employer_id', $this->employer->id)->whereNull('left_at')->pluck('id')->all());
        if ($alone !== null && in_array($alone->id, $ids, true)) {
            $ids = [$alone->id, ...array_values(array_diff($ids, [$alone->id]))];
        }
        $groups->move($this->employer, $ids, null, $hr);
        foreach (EmployeeGroup::orderBy('id')->get() as $i => $group) {
            $groups->move($this->employer, array_splice($ids, 0, $i + 1), $group, $hr);
        }
        // The fourth person is given credits later in one test: anyone else may leave.
        $fourth = Employee::where('employer_id', $this->employer->id)->orderBy('id')->skip(3)->value('id');
        app(EmployeeLeaving::class)->left(Employee::findOrFail(array_values(array_diff($ids, [$fourth]))[0]), $hr);
    }

    private function everyoneBack(User $hr): void
    {
        Employee::where('employer_id', $this->employer->id)->whereNotNull('left_at')->get()->each(fn (Employee $e) => app(EmployeeLeaving::class)->back($e, $hr));
    }

    /** Opens everything HR can, and keeps every amount on it. */
    private function look(bool $everyReport = true): void
    {
        $this->signIn(Role::EmployerAdmin);
        $now = now()->setTimezone('America/New_York');
        $ranges = collect(range(0, 2))->map(fn ($back) => $now->copy()->startOfMonth()->subMonths($back))
            ->flatMap(fn (Carbon $m) => [[$m, $m->copy()->endOfMonth()], [$m->copy()->startOfQuarter(), $m->copy()->endOfQuarter()]])
            ->flatMap(fn ($r) => array_map(fn ($uri) => $uri.'?from='.$r[0]->toDateString().'&to='.$r[1]->toDateString(), ['/employer/payroll.csv', '/employer/payroll-tax']))
            // One gift's own page (ADR 0065).
            ->push('/employer/payroll-tax/year?year=2026', '/employer/payroll-tax/year.csv?year=2026')
            ->push('/employer/payroll-tax/gifts/'.$this->employer->creditAllocations()->orderBy('id')->value('id'));

        // Every month and quarter of the report (ADR 0060), as a page and as a file.
        $reports = collect((new EmployerReport($this->employer->fresh(), true))->choices())
            ->when(! $everyReport, fn ($all) => $all->filter(fn (Period $p) => $p->end()->gte($now->copy()->startOfMonth()->subMonth())))
            ->flatMap(fn (Period $p) => ["/employer/reports?period={$p->key}", "/employer/reports.csv?period={$p->key}"]);

        $total = (int) (new EmployerSpending($this->employer->fresh()))->month($now)['rows']->sum('cents');
        $new = $total !== 0 && ! isset($this->seen[$total]);
        $first = $this->open === null;

        // The home page is the demo's own totals, of fictional people only (HonestyLabelsWorldTest).
        foreach (collect($this->open ?? $this->pages())->reject(fn ($uri) => $uri === '/')->concat($ranges)->concat($reports)->push('/employer?all_given=1&all_purchases=1') as $uri) {
            $response = $this->get($uri);
            if ($first && $response->isOk() && ! str_contains($uri, '?')) {
                $this->open[] = $uri;
            }
            $this->assertLessThan(500, $response->getStatusCode(), $uri);
            if (preg_match("~^/employer(/|\?|$)~", $uri) === 1) {
                $this->assertSame(200, $response->getStatusCode(), $uri.' must open, or this test looks at nothing');
            }
            if (! $response->isOk()) {
                continue;
            }
            $body = str_contains((string) $response->headers->get('Content-Disposition'), 'attachment') ? $response->streamedContent() : $response->getContent();
            $this->keep((string) $body);
        }
        // The BID's report could reach them too (Finn, 2026-12-29): fewer than 3 employers take part here.
        $this->signIn(Role::BidAdmin);
        $district = collect((new DistrictReport($this->employer->district, 'Example BID'))->choices())
            ->when(! $everyReport, fn ($all) => $all->filter(fn (Period $p) => $p->end()->gte($now->copy()->startOfMonth()->subMonth())));
        foreach ($district as $period) {
            $this->keep($this->get("/bid-admin/reports?period={$period->key}")->assertOk()->getContent());
            $this->keep($this->get("/bid-admin/reports.csv?period={$period->key}")->assertOk()->streamedContent());
        }
        $this->totals += $new && isset($this->seen[$total]) ? 1 : 0;
    }

    private function keep(string $body): void
    {
        preg_match_all('/(?<![\d.])(\d{1,3}(?:,\d{3})+|\d+)\.(\d{2})(?!\d)/', $body, $found, PREG_SET_ORDER);
        foreach ($found as [, $dollars, $cents]) {
            $this->seen[(int) str_replace(',', '', $dollars) * 100 + (int) $cents] = true;
        }
    }

    /** @return array<int, string> cents => what it would give away */
    private function secrets(): array
    {
        $rows = Measures::employer($this->other ?? $this->employer)->spending();
        $dc = fn ($row, string $format) => $row->at->copy()->setTimezone('America/New_York')->format($format);
        $quarter = fn ($row) => $dc($row, 'Y').' Q'.$row->at->copy()->setTimezone('America/New_York')->quarter;
        $secrets = [];

        foreach ($rows->groupBy('employee_id') as $person => $own) {
            foreach ([
                'one payment' => fn ($r) => $r->redemption_id, 'a week' => fn ($r) => $dc($r, 'o-W'), 'a month' => fn ($r) => $dc($r, 'Y-m'), 'a quarter' => $quarter, 'in all' => fn () => 'all',
                'a kind in a month' => fn ($r) => $dc($r, 'Y-m').$r->category, 'a kind in a quarter' => fn ($r) => $quarter($r).$r->category, 'a kind in all' => fn ($r) => $r->category,
            ] as $what => $by) {
                foreach ($own->groupBy($by) as $part => $in) {
                    $secrets[(int) $in->sum('cents')] = "person {$person}, {$what} ({$part})";
                }
            }
            $secrets[Employee::findOrFail($person)->balanceCents()] = "person {$person}, what is left";
        }
        // And a month with too few people, together.
        foreach ($rows->groupBy(fn ($r) => $dc($r, 'Y-m'))->reject(SmallGroups::enough(...)) as $month => $in) {
            $secrets[(int) $in->sum('cents')] = "the few people of {$month} together";
        }
        // And a kind of shop too few people paid at: "Other" always holds a second kind, so nobody can name it.
        foreach ([fn ($r) => $dc($r, 'Y-m'), $quarter] as $by) {
            foreach ($rows->groupBy(fn ($r) => $by($r).' '.MerchantGroups::groupOf($r->category)) as $kind => $in) {
                if (! SmallGroups::safePart($in)) {
                    $secrets[(int) $in->sum('cents')] = "a hidden kind of shop ({$kind})";
                }
            }
        }
        unset($secrets[0]);

        return $secrets;
    }

    /** @param  list<int>  $amounts @return list<string> */
    private function workedOut(array $amounts, array $secrets): array
    {
        $found = [];
        foreach ($amounts as $i => $a) {
            foreach ([0, ...array_slice($amounts, $i + 1)] as $b) {
                foreach ([$a + $b, abs($a - $b)] as $try) {
                    if (isset($secrets[$try])) {
                        $found[] = "{$secrets[$try]}: from {$a} and {$b}";
                    }
                }
            }
        }

        return array_values(array_unique($found));
    }

    public function test_six_months_of_pages_and_files_never_give_away_what_one_person_spent(): void
    {
        $random = new Randomizer(new Mt19937(20261229));
        foreach (['2026-07' => 12, '2026-08' => 3, '2026-09' => 6, '2026-10' => 9, '2026-11' => 5, '2026-12' => 12] as $month => $spenders) {
            $this->month($month, $spenders, $random);
            $end = Carbon::parse($month.'-01', 'America/New_York');
            $this->travelTo($this->dc($end->copy()->endOfMonth()->format('Y-m-d').' 20:00'));
            $this->regroup($random);
            $this->look();
            $this->regroup($random);
            $this->travelTo($this->dc($end->copy()->addMonth()->format('Y-m-05').' 12:00'));
            $this->look();
        }

        $amounts = array_keys($this->seen);
        $secrets = $this->secrets();
        $spent = Measures::employer($this->employer);

        $this->assertContains('/employer/groups', $this->open, 'The Groups page was swept too');
        $this->assertContains('/employer/payroll-tax', $this->open, 'and Payroll & Tax');
        $this->assertGreaterThan(3, $this->totals, 'It did look: the months\' updates are there');
        $this->assertContains($spent->spentCents($this->dc('2026-12-01'), $this->dc('2027-01-01')), $amounts, 'December opened complete on January 5');
        $this->assertNotContains($spent->spentCents($this->dc('2026-08-01'), $this->dc('2026-09-01')), $amounts, 'August had 3 people');
        $this->assertGreaterThan(100, count($secrets));
        $this->assertSame([], $this->workedOut($amounts, $secrets));

        // The test itself: one balance on a page, as before, would be caught.
        $person = Employee::orderBy('id')->firstOrFail();
        $this->assertNotSame([], $this->workedOut([...$amounts, $person->balanceCents()], $secrets));
    }

    public function test_reloading_everything_after_each_payment_never_gives_away_one_payment(): void
    {
        $random = new Randomizer(new Mt19937(31));
        $ledger = app(CreditLedger::class);
        $people = Employee::orderBy('id')->get();
        $shops = Merchant::orderBy('id')->get();
        $this->travelTo($this->dc('2026-07-01 08:00'));
        $ledger->purchase($this->employer, 20_000_000_00, 'TEST-1');
        $ledger->purchase($this->employer, 20_000_000_00, 'TEST-2');
        foreach ($people as $person) {
            $ledger->allocate($this->employer, $person, $random->getInt(1_000_000_00, 2_000_000_00));
        }
        $this->look();

        // Days 2 to 24: anyone, up to three a day. Days 29 to 31: one person alone, after the last update that can show.
        $plan = [];
        foreach (range(2, 24) as $day) {
            foreach (range(1, $random->getInt(1, 3)) as $n) {
                $plan[] = [$day, 8 + 3 * $n, $random->getInt(0, self::PEOPLE - 1)];
            }
        }
        array_push($plan, [29, 9, 0], [30, 12, 0], [31, 17, 0]);
        $sent = $refund = null;

        foreach ($plan as $i => [$day, $hour, $who]) {
            $this->travelTo($at = $this->dc(sprintf('2026-07-%02d %02d:15', $day, $hour)));
            $shop = $shops[$random->getInt(0, $shops->count() - 1)];
            $cents = $random->getInt(1_000_00, 60_000_00);
            match (true) {
                $i === 6 => $sent = $this->line($people[$who], $shop, $cents, Redemption::STATUS_UNDER_REVIEW),
                $i === 12 => $this->sendBack($sent),
                $i === 15 => $ledger->purchase($this->employer, $random->getInt(1_000_00, 9_000_000_00), 'TEST-3'),
                $i === 18 => $ledger->allocate($this->employer, $people[3], $random->getInt(1_000_00, 900_000_00)),
                $i === 22 => $this->refund($refund, intdiv($refund->amount_cents, 3)),
                default => $refund = $this->pay($people[$who], $shop, $cents, $at),
            };
            // Whoever paid now sits in a group of one, or the last ones moved: no page may change with it (ADR 0061).
            $this->regroup($random, $people[$who]);
            $this->look();
        }
        foreach (['08-01', '08-02', '08-04', '08-05', '08-06'] as $day) {
            $this->travelTo($this->dc("2026-{$day} 10:00"));
            $this->look();
        }

        $this->assertGreaterThan(2, $this->totals, 'It did look: more than one update of the month is there');
        $this->assertLessThan(8, $this->totals, 'and nothing like one for each payment');
        $this->assertSame([], $this->workedOut(array_keys($this->seen), $this->secrets()));
    }

    /**
     * Two employers, and the HR admin of one reads the BID's report next to
     * their own pages, looking for what the other's people spent.
     */
    public function test_the_bid_report_never_gives_away_another_employers_people(): void
    {
        $this->other = Employer::create(['name' => 'Other Employer', 'monthly_allowance_cents' => 15000, 'staff_count' => 30, 'district_id' => $this->employer->district_id]);
        $others = Collection::times(8, fn ($n) => Employee::create(['employer_id' => $this->other->id, 'display_name' => "Other Person{$n}"]));
        $shops = Merchant::orderBy('id')->get();
        $random = new Randomizer(new Mt19937(12));

        // The other employer: 1 person, then 3, then 7 with one alone at the gym.
        foreach (['2026-07' => 1, '2026-08' => 3, '2026-09' => 7] as $month => $spenders) {
            $this->month($month, 12, $random);
            app(CreditLedger::class)->purchase($this->other, 20_000_000_00, "TEST-OTHER-{$month}");
            foreach ($others as $person) {
                app(CreditLedger::class)->allocate($this->other, $person, $random->getInt(1_000_000_00, 2_000_000_00));
            }
            foreach ($others->take($spenders) as $person) {
                foreach (range(1, 4) as $n) {
                    $this->pay($person, $shops[$random->getInt(0, 3)], $random->getInt(1_000_00, 200_000_00), $this->dc(sprintf('%s-%02d 12:20', $month, $random->getInt(1, 27))));
                }
            }
            $this->pay($others->first(), $shops[4], $random->getInt(1_000_00, 100_000_00), $this->dc("{$month}-15 12:00"));
            foreach (['10', '18', '26'] as $day) {
                $this->travelTo($this->dc("{$month}-{$day} 09:00"));
                $this->look();
            }
            $this->travelTo($this->dc(Carbon::parse($month.'-01')->addMonth()->format('Y-m-05').' 12:00'));
            $this->look();
        }

        $amounts = array_keys($this->seen);
        [$from, $to] = [$this->dc('2026-09-01'), $this->dc('2026-10-01')];
        $this->assertContains(Measures::employer($this->employer)->spentCents($from, $to) + Measures::employer($this->other)->spentCents($from, $to), $amounts, 'September has enough people of both: it did look');
        $this->assertSame([], $this->workedOut($amounts, $this->secrets()));

        // The test itself: the whole district's July, live as before, would give the one person away.
        $july = Measures::district($this->employer->district)->spentCents($this->dc('2026-07-01'), $this->dc('2026-08-01'));
        $this->assertNotSame([], $this->workedOut([...$amounts, $july], $this->secrets()));
    }

    /** "Other" is never one kind of shop, in a month, a quarter or a district (Finn, 2026-12-29). */
    public function test_other_always_combines_at_least_two_kinds_of_shop(): void
    {
        $random = new Randomizer(new Mt19937(8));
        $labels = ['cafe' => 'Food & drink', 'retail' => 'Shops', 'salon' => 'Services', 'fitness' => 'Health & fitness'];
        $withOther = 0;
        foreach (range(1, 600) as $ignored) {
            $parts = Collection::times($random->getInt(1, 3), fn () => Collection::times($random->getInt(1, 45), fn () => (object) [
                'employee_id' => $random->getInt(1, 14), 'category' => array_keys($labels)[min(3, $random->getInt(0, $random->getInt(1, 9)))], 'refund' => $refund = $random->getInt(1, 12) === 1,
                'cents' => ($refund ? -1 : 1) * $random->getInt(1, 3000),
            ]));
            $shown = array_column(EmployerMetrics::categories($parts), 'cents', 'label');
            if (! isset($shown['Other'])) {
                continue;
            }
            $withOther++;
            $rows = $parts->flatten(1);
            $hidden = $rows->where('refund', false)->pluck('category')->unique()->reject(fn ($c) => isset($shown[$labels[$c]]));
            $this->assertGreaterThanOrEqual(2, $hidden->count(), json_encode($shown));
            $this->assertSame((int) $rows->sum('cents'), array_sum($shown), 'Nothing is lost');
        }
        $this->assertGreaterThan(30, $withOther);

        // By hand: everyone at the cafe and the shop, one person at the gym. "Other" alone would be the gym, so the shop joins it.
        $pay = fn (int $who, string $category, int $cents) => (object) ['employee_id' => $who, 'category' => $category, 'refund' => false, 'cents' => $cents];
        $rows = collect(range(1, 10))->flatMap(fn ($n) => [$pay($n, 'cafe', 900), $pay($n, 'retail', 500)])->push($pay(1, 'fitness', 300));
        $this->assertSame([['label' => 'Food & drink', 'cents' => 9000], ['label' => 'Other', 'cents' => 5300]], EmployerMetrics::categories([$rows]));
    }

    /** Only its own line on the ledger: held, waiting for a person. */
    private function line(Employee $person, Merchant $shop, int $cents, string $status): Redemption
    {
        $redemption = Redemption::create(['employee_id' => $person->id, 'merchant_id' => $shop->id, 'amount_cents' => $cents, 'status' => $status, 'scored_by' => 'seed', 'created_at' => now()]);
        CreditLedgerEntry::create(['redemption_id' => $redemption->id, 'employee_id' => $person->id, 'type' => CreditLedgerEntry::TYPE_REDEMPTION, 'amount_cents' => -$cents, 'description' => 'Synthetic test line', 'created_at' => now()]);

        return $redemption;
    }

    private function sendBack(Redemption $held): void
    {
        $held->forceFill(['status' => Redemption::STATUS_REJECTED])->save();
        CreditLedgerEntry::create(['redemption_id' => $held->id, 'employer_id' => $this->employer->id, 'type' => CreditLedgerEntry::TYPE_REVIEW_DENIED_TO_EMPLOYER, 'amount_cents' => $held->amount_cents, 'description' => 'Synthetic test line', 'created_at' => now()]);
    }

    private function refund(Redemption $sale, int $cents): void
    {
        foreach ([['employee_id' => $sale->employee_id, 'type' => CreditLedgerEntry::TYPE_REFUND, 'amount_cents' => $cents], ['merchant_id' => $sale->merchant_id, 'type' => CreditLedgerEntry::TYPE_MERCHANT_REFUNDED, 'amount_cents' => -$cents]] as $entry) {
            CreditLedgerEntry::create($entry + ['redemption_id' => $sale->id, 'description' => 'Synthetic test line', 'created_at' => now()]);
        }
    }

    /** Every way of splitting: what is not shown is never about too few people, or mostly one. */
    public function test_what_is_left_out_of_a_split_can_never_be_worked_out(): void
    {
        $random = new Randomizer(new Mt19937(5));
        // Worked out here on its own, not by the class under test: 5 people who paid, and nobody over half.
        $safe = function (Collection $rows): bool {
            $own = [];
            foreach ($rows as $row) {
                $own[$row->employee_id] = ($own[$row->employee_id] ?? 0) + $row->cents;
            }
            $payers = array_unique(array_column(array_filter($rows->all(), fn ($row) => ! $row->refund), 'employee_id'));

            return count($payers) >= 5 && max($own) * 2 <= array_sum($own);
        };
        $splits = 0;
        foreach (range(1, 400) as $ignored) {
            $rows = Collection::times($random->getInt(1, 40), fn ($i) => (object) [
                'employee_id' => $random->getInt(1, 14), 'part' => $random->getInt(1, 5), 'refund' => $refund = $random->getInt(1, 10) === 1,
                'cents' => ($refund ? -1 : 1) * $random->getInt(1, $random->getInt(1, 6) === 1 ? 50000 : 3000),
            ]);
            ['shown' => $shown, 'other' => $other] = SmallGroups::split($rows, fn ($row) => $row->part);

            $this->assertSame((int) $rows->sum('cents'), (int) $shown->flatten(1)->sum('cents') + (int) $other->sum('cents'), 'Nothing is lost');
            foreach ($shown as $part) {
                $this->assertTrue($safe($part));
            }
            if ($shown->isNotEmpty() && $other->isNotEmpty()) {
                $this->assertTrue($safe($other));
                $splits++;
            }
        }
        $this->assertGreaterThan(20, $splits);
    }
}
