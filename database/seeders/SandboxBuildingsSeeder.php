<?php

namespace Database\Seeders;

use App\Enums\Occasion;
use App\Enums\OrganizationKind;
use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\Reports\EmployerSpending;
use App\Services\Sandbox\SandboxTemplateBuilder;
use App\Services\Solvency\SolvencyCheck;
use App\Services\Solvency\SolvencyGuard;
use App\Support\TaxBreakdown;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * Two fictional residential buildings with one manager, in the sandbox's
 * fictional district, Larkspur Row (ADR 0062). In the larger one enough
 * residents spend for its report to show figures; in the smaller one fewer
 * than 5 do, so a landlord sees the privacy rule work.
 *
 * Sandboxes only: run() refuses unless the default connection is the sandbox
 * template being built. It is the only code outside tests that makes a
 * building (BuildingsOnlyInTheSandboxTest). It adds rows and changes none:
 * the buildings' residents spent only at the shops added here, because the
 * district's other shops opened on the day the template was built.
 */
class SandboxBuildingsSeeder
{
    public const LARGER = 'The Alderwick';

    public const SMALLER = 'Fennimore House';

    public const MONTHS = 4;

    public const SEED = 20270103;

    private const AMOUNTS = ['monthly_allowance_cents' => 3000, 'move_in_cents' => 10000, 'renewal_cents' => 7500, 'referral_cents' => 5000];

    /** [name, category, address, [latitude, longitude]], inside the district's rectangle. */
    public const SHOPS = [
        ['Fernwhistle Tea Room', 'cafe', '1400 block of N St NW', [38.90720, -77.03200]],
        ['Thistledown Kitchen', 'restaurant', '1300 block of Massachusetts Ave NW', [38.90640, -77.03080]],
        ['Quillmoor Books', 'retail', '1400 block of Rhode Island Ave NW', [38.90760, -77.03310]],
        ['Copperquill Salon', 'salon', '1300 block of L St NW', [38.90400, -77.03050]],
        ['Slatebridge Fitness', 'fitness', '1400 block of L St NW', [38.90410, -77.03290]],
    ];

    private const TYPICAL = ['cafe' => [450, 1250], 'restaurant' => [1200, 2600], 'retail' => [900, 2800], 'salon' => [2000, 4200], 'fitness' => [1500, 2400]];

    private const FIRST = ['Amara', 'Bastian', 'Celeste', 'Dmitri', 'Elowen', 'Farid', 'Greta', 'Hollis', 'Ingrid', 'Joaquin', 'Keziah', 'Lucian', 'Maren', 'Nikhil', 'Odette', 'Pascal', 'Quincy', 'Rosalind', 'Soren', 'Tamsin', 'Ulric', 'Vesper', 'Wendell', 'Xiomara', 'Yusuf', 'Zelda'];

    private const LAST = ['Ashgrove', 'Birchwell', 'Coldbrook', 'Dunmarrow', 'Eastlake', 'Fairwater', 'Glenhollow', 'Hartsmere', 'Ironwood', 'Juniperson', 'Kestrelton'];

    public function run(District $district, User $manager): void
    {
        if (DB::getDefaultConnection() !== SandboxTemplateBuilder::CONNECTION) {
            throw new RuntimeException('The demo buildings are for sandbox templates only. Nothing was seeded.');
        }

        app(SolvencyGuard::class)->paused(fn () => DB::transaction(fn () => $this->seed($district, $manager)));

        $history = app(SolvencyCheck::class)->history();
        if (! $history->passed()) {
            throw new RuntimeException('The demo buildings break the solvency rule. '.$history->summary());
        }
    }

    private function seed(District $district, User $manager): void
    {
        $random = new Randomizer(new Mt19937(self::SEED));
        $thisMonth = now()->setTimezone(config('fraud.timezone'))->startOfMonth();
        $opened = $thisMonth->copy()->subMonths(self::MONTHS + 1)->utc();
        $shops = collect(self::SHOPS)->map(fn (array $s) => Merchant::create([
            'name' => $s[0], 'category' => $s[1], 'address' => $s[2], 'district_id' => $district->id,
            'latitude' => $s[3][0], 'longitude' => $s[3][1], 'district_approved_at' => $opened, 'live_at' => $opened,
        ]));

        // How many live there, and how many of them ever spend.
        foreach ([[self::LARGER, 26, 20], [self::SMALLER, 7, 3]] as $n => [$name, $residents, $spenders]) {
            $building = (new Employer(['name' => $name, 'district_id' => $district->id, 'staff_count' => $residents] + self::AMOUNTS))
                ->forceFill(['kind' => OrganizationKind::Building->value]);
            $building->save();
            OrganizationMembership::ensure($manager, Role::EmployerAdmin, $building);
            $people = Collection::times($residents, fn (int $i) => Employee::create([
                'employer_id' => $building->id, 'display_name' => self::FIRST[($i - 1 + 9 * $n) % count(self::FIRST)].' '.self::LAST[(3 * $i + $n) % count(self::LAST)],
            ]));
            $this->months($building, $people, $spenders, $shops, $thisMonth, $random);
        }
        $this->payShops($shops, $thisMonth);
    }

    /** Four finished months and this one so far: credits on the 1st, a few extra gifts, then purchases. */
    private function months(Employer $building, Collection $people, int $spenders, Collection $shops, Carbon $thisMonth, Randomizer $random): void
    {
        $ledger = app(CreditLedger::class);
        $left = [];
        foreach (range(0, self::MONTHS) as $n) {
            $month = $thisMonth->copy()->subMonths(self::MONTHS - $n);
            // Move-in gifts for everyone at the start, then one renewal and one referral a month.
            $gifts = $people->map(fn (Employee $p) => [$p, Occasion::Monthly, 1])->all();
            if ($n === 0) {
                array_push($gifts, ...$people->map(fn (Employee $p) => [$p, Occasion::MoveIn, 1])->all());
            }
            $gifts[] = [$people[(2 * $n + 1) % $people->count()], Occasion::Renewal, 2];
            $gifts[] = [$people[(3 * $n + 2) % $people->count()], Occasion::Referral, 2];

            $total = array_sum(array_map(fn (array $g) => $building->occasionCents($g[1]), $gifts));
            $ledger->purchase($building, (int) (ceil(($total + 20000) / 50000) * 50000), 'Building '.$month->format('Y-m').' '.$building->id, $month->copy()->setTime(5, 0)->utc());
            foreach ($gifts as [$person, $occasion, $day]) {
                $at = $month->copy()->day($day)->setTime(6, 0)->utc();
                if ($at->isFuture()) {
                    continue;
                }
                $ledger->allocate($building, $person, $building->occasionCents($occasion), $at, $occasion);
                $left[$person->id] = ($left[$person->id] ?? 0) + $building->occasionCents($occasion);
            }

            foreach ($people->take($spenders) as $i => $person) {
                foreach (range(1, $random->getInt(1, 3)) as $visit) {
                    $shop = $shops[($i + $visit + $random->getInt(0, 1)) % $shops->count()];
                    [$low, $high] = self::TYPICAL[$shop->category];
                    $cents = intdiv($random->getInt($low, $high), 5) * 5;
                    $at = $month->copy()->day($random->getInt(3, 27))->setTime($random->getInt(9, 19), $random->getInt(0, 59))->utc();
                    if ($at->isFuture() || $cents > $left[$person->id]) {
                        continue;
                    }
                    $left[$person->id] -= $cents;
                    $this->sale($ledger, $person, $shop, $cents, $at);
                }
            }
        }
    }

    private function sale(CreditLedger $ledger, Employee $person, Merchant $shop, int $cents, Carbon $at): void
    {
        $sale = Redemption::create([
            'employee_id' => $person->id, 'merchant_id' => $shop->id, 'amount_cents' => $cents, 'status' => Redemption::STATUS_APPROVED,
            'scored_by' => 'seed', 'created_at' => $at, 'tax_basis' => TaxBreakdown::INCLUDED,
        ]);
        CreditLedgerEntry::create([
            'employee_id' => $person->id, 'amount_cents' => -$cents, 'type' => CreditLedgerEntry::TYPE_REDEMPTION, 'redemption_id' => $sale->id,
            'description' => 'Redemption at '.$shop->name, 'created_at' => $at,
        ]);
        $ledger->creditMerchant($sale, $at);
    }

    /** Every shop is paid at the end of each finished month (simulated), before that month's report opens on the 5th. */
    private function payShops(Collection $shops, Carbon $thisMonth): void
    {
        foreach (range(1, self::MONTHS) as $back) {
            $month = $thisMonth->copy()->subMonths(self::MONTHS - $back + 1);
            $at = $month->copy()->endOfMonth()->setTime(20, 0)->utc();
            assert($at->lt(EmployerSpending::opensOn($month)));
            foreach ($shops as $shop) {
                $owed = (int) DB::table('credit_ledger_entries')->where('merchant_id', $shop->id)->where('created_at', '<', $at)->sum('amount_cents');
                if ($owed > 0) {
                    app(CreditLedger::class)->payout($shop, $owed, MerchantPayout::STATUS_SIMULATED, $at);
                }
            }
        }
    }
}
