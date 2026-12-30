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
use App\Services\CreditLedger;
use App\Services\Reports\EmployerReport;
use App\Services\Reports\EmployerSpending;
use App\Services\Reports\Measures;
use App\Services\Reports\PaidToShops;
use App\Services\Reports\Period;
use App\Services\Reports\SmallGroups;
use App\Support\MerchantGroups;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\MakesBuildings;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Concerns\SweepsPages;
use Tests\TestCase;

/**
 * A nosy landlord (ADR 0062): NosyHrAdminTest for one manager of two
 * buildings. For six months they open every page and file, in both buildings,
 * and the combined total, while shops are paid one sale at a time. Then they
 * try every amount, and every sum and difference of two, against what each
 * resident spent, what a small building spent in all, and what a hidden kind
 * of shop, or a hidden paid or unpaid part, came to. A match fails.
 *
 * Amounts are huge and random, so a match is never chance.
 */
class NosyBuildingManagerTest extends TestCase
{
    use MakesBuildings, PlacesMerchantsInTheDistrict, RefreshDatabase, SweepsPages;

    private User $manager;

    /** @var list<Employer> the large one, then the small one */
    private array $buildings;

    /** @var Collection<int, Merchant> */
    private Collection $shops;

    /** @var array<int, true> every amount seen, in cents */
    private array $seen = [];

    /** @var list<string>|null */
    private ?array $open = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo($this->dc('2026-06-30 12:00'));
        $district = $this->inTheDistrict()['district_id'];
        $this->manager = User::factory()->withoutMembership()->role(Role::EmployerAdmin)->create();
        $this->buildings = [$this->makeBuilding('Example House', $district, 12, $this->manager), $this->makeBuilding('Sample Court', $district, 7, $this->manager)];
        $this->shops = collect(['cafe', 'restaurant', 'retail', 'salon', 'fitness'])
            ->map(fn ($category, $i) => Merchant::create(['name' => "Example Shop {$i}", 'category' => $category, 'address' => "{$i} Test St NW", ...$this->inTheDistrict()]));
    }

    private function dc(string $at): Carbon
    {
        return Carbon::parse($at, 'America/New_York')->utc();
    }

    private function pay(Employee $person, Merchant $shop, int $cents, Carbon $at): Redemption
    {
        $sale = Redemption::create(['employee_id' => $person->id, 'merchant_id' => $shop->id, 'amount_cents' => $cents, 'status' => Redemption::STATUS_APPROVED, 'scored_by' => 'seed', 'created_at' => $at]);
        CreditLedgerEntry::create(['redemption_id' => $sale->id, 'employee_id' => $person->id, 'type' => CreditLedgerEntry::TYPE_REDEMPTION, 'amount_cents' => -$cents, 'description' => 'Synthetic test line', 'created_at' => $at]);
        app(CreditLedger::class)->creditMerchant($sale, $at);

        return $sale;
    }

    /** A shop is paid for one sale, as Stripe payouts are. */
    private function payShop(Redemption $sale, Carbon $at): void
    {
        $payout = MerchantPayout::create(['merchant_id' => $sale->merchant_id, 'redemption_id' => $sale->id, 'amount_cents' => $sale->amount_cents, 'status' => MerchantPayout::STATUS_SIMULATED, 'paid_at' => $at]);
        CreditLedgerEntry::create(['merchant_id' => $sale->merchant_id, 'merchant_payout_id' => $payout->id, 'type' => CreditLedgerEntry::TYPE_PAYOUT, 'amount_cents' => -$sale->amount_cents, 'description' => 'Synthetic test line', 'created_at' => $at]);
    }

    /** Opens everything the manager can, in both buildings, and keeps every amount on it. */
    private function look(): void
    {
        $this->actingAsWithoutMembership($this->manager);
        foreach ($this->buildings as $building) {
            $this->post(route('choose.store'), ['membership_id' => OrganizationMembership::where('user_id', $this->manager->id)->where('organization_id', $building->id)->value('id')]);
            $periods = collect((new EmployerReport($building->fresh(), true))->choices())
                ->flatMap(fn (Period $p) => ["/building/reports?period={$p->key}", "/building/reports.csv?period={$p->key}", "/building/all?period={$p->key}", "/building/all.csv?period={$p->key}"]);
            $first = $this->open === null;
            foreach (collect($this->open ?? $this->pages())->reject(fn ($uri) => $uri === '/')->concat($periods)->push('/building?all_given=1') as $uri) {
                $response = $this->get($uri);
                $this->assertLessThan(500, $response->getStatusCode(), $uri);
                if (str_starts_with($uri, '/building')) {
                    $this->assertSame(200, $response->getStatusCode(), $uri.' must open, or this test looks at nothing');
                }
                if (! $response->isOk()) {
                    continue;
                }
                if ($first && ! str_contains($uri, '?')) {
                    $this->open[] = $uri;
                }
                $body = str_contains((string) $response->headers->get('Content-Disposition'), 'attachment') ? $response->streamedContent() : $response->getContent();
                preg_match_all('/(?<![\d.])(\d{1,3}(?:,\d{3})+|\d+)\.(\d{2})(?!\d)/', (string) $body, $found, PREG_SET_ORDER);
                foreach ($found as [, $dollars, $cents]) {
                    $this->seen[(int) str_replace(',', '', $dollars) * 100 + (int) $cents] = true;
                }
            }
        }
    }

    /** @return array<int, string> cents => what it would give away */
    private function secrets(): array
    {
        $dc = fn ($row, string $format) => $row->at->copy()->setTimezone('America/New_York')->format($format);
        $quarter = fn ($row) => $dc($row, 'Y').' Q'.$row->at->copy()->setTimezone('America/New_York')->quarter;
        $secrets = [];
        foreach ($this->buildings as $building) {
            $rows = Measures::employer($building)->spending();
            foreach ($rows->groupBy('employee_id') as $person => $own) {
                foreach (['one payment' => fn ($r) => $r->redemption_id, 'a week' => fn ($r) => $dc($r, 'o-W'), 'a month' => fn ($r) => $dc($r, 'Y-m'), 'a quarter' => $quarter, 'in all' => fn () => 'all',
                    'a kind in a month' => fn ($r) => $dc($r, 'Y-m').$r->category, 'a kind in all' => fn ($r) => $r->category] as $what => $by) {
                    foreach ($own->groupBy($by) as $part => $in) {
                        $secrets[(int) $in->sum('cents')] = "resident {$person}, {$what} ({$part})";
                    }
                }
                $secrets[Employee::findOrFail($person)->balanceCents()] = "resident {$person}, what is left";
            }
            foreach ($rows->groupBy(fn ($r) => $dc($r, 'Y-m')) as $month => $in) {
                if (! SmallGroups::enough($in)) {
                    $secrets[(int) $in->sum('cents')] = "{$building->name}: the few residents of {$month} together";
                }
                foreach ($in->groupBy(fn ($r) => MerchantGroups::groupOf($r->category)) as $kind => $part) {
                    if (! SmallGroups::safePart($part)) {
                        $secrets[(int) $part->sum('cents')] = "{$building->name}: a hidden kind of shop ({$month} {$kind})";
                    }
                }
                // What was paid by the 5th, and what wasn't, where one of them is a few residents.
                if (PaidToShops::ofMonth($in, Carbon::parse($month.'-10', 'America/New_York')) === null) {
                    $by5th = MerchantPayout::where('paid_at', '<', EmployerSpending::opensOn(Carbon::parse($month.'-10', 'America/New_York'))->utc())->pluck('redemption_id')->flip();
                    foreach ($in->partition(fn ($r) => $by5th->has($r->redemption_id)) as $i => $part) {
                        $secrets[(int) $part->sum('cents')] = "{$building->name}: the ".($i === 0 ? 'paid' : 'unpaid')." part of {$month}";
                    }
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

    public function test_six_months_in_two_buildings_never_give_away_what_one_resident_spent(): void
    {
        $random = new Randomizer(new Mt19937(20261230));
        $ledger = app(CreditLedger::class);
        $unpaid = [];
        // [spenders in the large one, spenders in the small one, how many in 10 sales are paid in time]
        foreach (['2026-07' => [12, 3, 10], '2026-08' => [11, 6, 5], '2026-09' => [4, 2, 9], '2026-10' => [12, 7, 6], '2026-11' => [9, 4, 3], '2026-12' => [12, 5, 8]] as $month => [$large, $small, $inTime]) {
            $this->travelTo($this->dc("{$month}-01 09:00"));
            $sales = [];
            foreach ($this->buildings as $n => $building) {
                foreach (['A', 'B'] as $half) {
                    $ledger->purchase($building, 20_000_000_00, "TEST-{$month}-{$n}-{$half}");
                }
                $residents = $building->employees()->orderBy('id')->get();
                foreach ($residents as $i => $resident) {
                    $ledger->allocate($building, $resident, $random->getInt(2_000_000_00, 3_000_000_00), null, [Occasion::Monthly, Occasion::Renewal, Occasion::Referral][$i % 3]);
                }
                foreach ($residents->take([$large, $small][$n]) as $resident) {
                    foreach (range(1, $random->getInt(2, 5)) as $ignored) {
                        $sales[] = [$resident, $this->shops[$random->getInt(0, 3)], $random->getInt(1_000_00, 250_000_00), $random->getInt(1, 27)];
                    }
                }
                // One resident alone at the only gym.
                $sales[] = [$residents->first(), $this->shops[4], $random->getInt(1_000_00, 400_000_00), 14];
            }
            usort($sales, fn ($a, $b) => $a[3] <=> $b[3]);
            foreach ($sales as $i => [$resident, $shop, $cents, $day]) {
                // Look in the middle of the month too, on three days.
                foreach ([10, 18, 24] as $on) {
                    if ($day > $on && ($sales[$i - 1][3] ?? 0) <= $on) {
                        $this->travelTo($this->dc(sprintf('%s-%02d 21:00', $month, $on)));
                        $this->look();
                    }
                }
                $sale = $this->pay($resident, $shop, $cents, $this->dc(sprintf('%s-%02d 12:%02d', $month, $day, $random->getInt(0, 59))));
                $random->getInt(1, 10) <= $inTime ? $this->payShop($sale, $this->dc("{$month}-28 10:00")) : $unpaid[] = $sale;
            }
            $next = Carbon::parse($month.'-01')->addMonth()->format('Y-m');
            foreach (['04', '05'] as $day) {
                $this->travelTo($this->dc("{$next}-{$day} 08:00"));
                $this->look();
            }
            // The late ones are paid after the 5th, one by one: "Paid to shops" must not follow.
            foreach (array_splice($unpaid, 0, 3) as $n => $sale) {
                $this->travelTo($this->dc(sprintf('%s-%02d 10:00', $next, 6 + $n)));
                $this->payShop($sale, now());
                $this->look();
            }
        }

        $amounts = array_keys($this->seen);
        $secrets = $this->secrets();
        $large = Measures::employer($this->buildings[0]);
        $december = [$this->dc('2026-12-01'), $this->dc('2027-01-01')];
        $this->assertContains('/building/all', $this->open);
        $this->assertContains($large->spentCents(...$december), $amounts, 'It did look: December is there');
        $this->assertContains($large->spentCents(...$december) + Measures::employer($this->buildings[1])->spentCents(...$december), $amounts, 'and both buildings together');
        $this->assertNotContains(Measures::employer($this->buildings[1])->spentCents($this->dc('2026-09-01'), $this->dc('2026-10-01')), $amounts, 'In September 2 residents of the small one spent');
        $this->assertNotSame([], preg_grep('/part of/', $secrets), 'Some paid and unpaid parts were hidden');
        $this->assertGreaterThan(200, count($secrets));
        $this->assertSame([], $this->workedOut($amounts, $secrets));

        // The test itself: a total with the small building's September in it would be caught.
        $september = [$this->dc('2026-09-01'), $this->dc('2026-10-01')];
        $this->assertNotSame([], $this->workedOut([...$amounts, Measures::employer($this->buildings[1])->spentCents(...$september)], $secrets));
    }
}
