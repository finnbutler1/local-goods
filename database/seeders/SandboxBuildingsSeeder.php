<?php

namespace Database\Seeders;

use App\Enums\Occasion;
use App\Enums\OrganizationKind;
use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Invitation;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\MerchantProduct;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\Reports\EmployerSpending;
use App\Services\Sandbox\SandboxRoutes;
use App\Services\Sandbox\SandboxTemplateBuilder;
use App\Services\Solvency\SolvencyCheck;
use App\Services\Solvency\SolvencyGuard;
use App\Support\SalesTax;
use App\Support\TaxBreakdown;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    /** Each shop's menu, in SHOPS order: [name, price in cents]. */
    private const MENUS = [
        [['Pot of tea', 450], ['Oat scone', 425], ['Cucumber sandwich', 850]],
        [['Tomato soup', 900], ['Grilled cheese', 1150], ['Noodle bowl', 1450]],
        [['Paperback', 1600], ['Notebook', 950], ['Birthday card', 550]],
        [['Haircut', 3800], ['Fringe trim', 2000]],
        [['Drop-in class', 1800], ['Yoga mat rental', 500]],
    ];

    /** Each building: [name, residents, how many of them ever spend, how many have a login, how many have an open invite]. The rest have neither. */
    private const BUILDINGS = [[self::LARGER, 26, 20, 23, 1], [self::SMALLER, 7, 3, 5, 1]];

    /** The sandbox's Resident login: moved into the larger building this month, with no move-in gift yet, so a visitor can give it. */
    public const RESIDENT = 'Wren Halloway';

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
        // A month before the first gifts: the manager, the buildings and the shops were there first.
        $opened = $thisMonth->copy()->subMonths(self::MONTHS + 1)->utc();
        self::since('users', $manager->id, $opened);
        $shops = collect(self::SHOPS)->map(fn (array $s) => Merchant::create([
            'name' => $s[0], 'category' => $s[1], 'address' => $s[2], 'district_id' => $district->id,
            'latitude' => $s[3][0], 'longitude' => $s[3][1], 'district_approved_at' => $opened, 'live_at' => $opened,
        ]));
        foreach ($shops as $n => $shop) {
            foreach (self::MENUS[$n] as $position => [$item, $cents]) {
                MerchantProduct::create(['merchant_id' => $shop->id, 'name' => $item, 'price_cents' => $cents, 'position' => $position, 'tax_category' => SalesTax::defaultFor($shop)]);
            }
        }

        foreach (self::BUILDINGS as $n => [$name, $residents, $spenders, $logins, $invites]) {
            $building = (new Employer(['name' => $name, 'district_id' => $district->id, 'staff_count' => $residents] + self::AMOUNTS))
                ->forceFill(['kind' => OrganizationKind::Building->value]);
            $building->save();
            self::since('employers', $building->id, $opened);
            self::since('organization_memberships', OrganizationMembership::ensure($manager, Role::EmployerAdmin, $building)->id, $opened);
            $people = Collection::times($residents, function (int $i) use ($building, $n, $residents, $logins, $invites, $opened, $thisMonth, $manager) {
                $isResidentLogin = $n === 0 && $i === $residents;
                $person = Employee::create(['employer_id' => $building->id, 'display_name' => $isResidentLogin ? self::RESIDENT
                    : self::FIRST[($i - 1 + 9 * $n) % count(self::FIRST)].' '.self::LAST[(3 * $i + $n) % count(self::LAST)]]);
                $since = $isResidentLogin ? $thisMonth->copy()->utc() : $opened->copy()->addDays(1 + $i % 20);
                self::since('employees', $person->id, $since);
                // Everyone who ever spends comes first, so they all have a login; the Resident login is the last one.
                if ($isResidentLogin || $i <= $logins - ($n === 0 ? 1 : 0)) {
                    $this->login($building, $person, $isResidentLogin ? SandboxRoutes::email('resident') : "resident-{$building->id}-{$i}@".config('sandbox.email_domain'), $since);
                } elseif ($i <= $logins - ($n === 0 ? 1 : 0) + $invites) {
                    $this->openInvite($building, $person, $manager);
                }

                return $person;
            });
            $this->months($building, $people, $spenders, $shops, $thisMonth, $random);
        }
        $this->payShops($shops, $thisMonth);
    }

    /** A login nobody knows a password for (the sandbox refuses passwords anyway), with its membership. */
    private function login(Employer $building, Employee $person, string $email, Carbon $since): void
    {
        // Written directly: the model would turn these words into a real password's hash.
        $user = User::findOrFail(DB::table('users')->insertGetId([
            'name' => $person->display_name, 'email' => $email, 'password' => '!sandbox-login-has-no-password',
            'email_verified_at' => $since, 'created_at' => $since, 'updated_at' => $since,
        ]));
        $person->update(['user_id' => $user->id]);
        self::since('organization_memberships', OrganizationMembership::ensure($user, Role::Employee, $building)->id, $since);
    }

    /** An invite sent two days ago and not used yet. Its link is not known to anyone; "New link" makes one that is. */
    private function openInvite(Employer $building, Employee $person, User $manager): void
    {
        $sent = now()->subDays(2);
        $invite = Invitation::forceCreate([
            'token_hash' => hash('sha256', Str::random(48)), 'organization_type' => OrganizationMembership::TYPE_EMPLOYER, 'organization_id' => $building->id,
            'role' => Role::Employee, 'email' => "invited-{$building->id}@".config('sandbox.email_domain'), 'employee_id' => $person->id,
            'invited_by_user_id' => $manager->id, 'expires_at' => $sent->copy()->addDays((int) config('invitations.days', 7)),
        ]);
        self::since('invitations', $invite->id, $sent);
    }

    private static function since(string $table, int $id, Carbon $at): void
    {
        DB::table($table)->where('id', $id)->update(['created_at' => $at, 'updated_at' => $at]);
    }

    /** Four finished months: credits on the 1st, a few extra gifts, then purchases. Then this month, so far. */
    private function months(Employer $building, Collection $people, int $spenders, Collection $shops, Carbon $thisMonth, Randomizer $random): void
    {
        $ledger = app(CreditLedger::class);
        $left = [];
        $newcomer = $people->firstWhere('display_name', self::RESIDENT);
        $settled = $people->reject(fn (Employee $p) => $newcomer !== null && $p->is($newcomer))->values();
        foreach (range(0, self::MONTHS) as $n) {
            $month = $thisMonth->copy()->subMonths(self::MONTHS - $n);
            $current = $n === self::MONTHS;
            // Move-in gifts for everyone at the start, then one renewal and one referral a month.
            $gifts = ($current ? $people : $settled)->map(fn (Employee $p) => [$p, Occasion::Monthly, 1])->all();
            if ($n === 0) {
                array_push($gifts, ...$settled->map(fn (Employee $p) => [$p, Occasion::MoveIn, 1])->all());
            }
            $gifts[] = [$settled[(2 * $n + 1) % $settled->count()], Occasion::Renewal, 2];
            $gifts[] = [$settled[(3 * $n + 2) % $settled->count()], Occasion::Referral, 2];

            $clock = self::clock($month);
            $total = array_sum(array_map(fn (array $g) => $building->occasionCents($g[1]), $gifts));
            $ledger->purchase($building, (int) (ceil(($total + 20000) / 50000) * 50000), 'Building '.$month->format('Y-m').' '.$building->id, $clock($month->copy()->setTime(5, 0)));
            $given = [];
            foreach ($gifts as [$person, $occasion, $day]) {
                $given[$day] ??= $clock($month->copy()->day($day)->setTime(6, 0));
                $ledger->allocate($building, $person, $building->occasionCents($occasion), $given[$day], $occasion);
                $left[$person->id] = ($left[$person->id] ?? 0) + $building->occasionCents($occasion);
            }

            // This month grows with its days, but from its first minute more than 5 residents of the larger building have spent.
            $buyers = $people->take($current ? min($spenders, 8 + intdiv(now()->setTimezone(config('fraud.timezone'))->day, 2)) : $spenders);
            foreach ($buyers as $i => $person) {
                foreach (range(1, $random->getInt(1, $current ? 1 : 3)) as $visit) {
                    $shop = $shops[($i + $visit + $random->getInt(0, 1)) % $shops->count()];
                    [$low, $high] = self::TYPICAL[$shop->category];
                    $cents = intdiv($random->getInt($low, $high), 5) * 5;
                    $at = $current ? self::soFar(max($given), $random)
                        : $month->copy()->day($random->getInt(3, 27))->setTime($random->getInt(9, 19), $random->getInt(0, 59))->utc();
                    if ($cents > $left[$person->id]) {
                        continue;
                    }
                    $left[$person->id] -= $cents;
                    $this->sale($ledger, $person, $shop, $cents, $at);
                }
            }
            if ($current && $newcomer !== null) {
                $this->sale($ledger, $newcomer, $shops[0], self::MENUS[0][2][1], self::soFar(max($given), $random));
            }
        }
    }

    /**
     * The planned moments of a month, in order. One that hasn't come yet (the
     * sandbox was opened early on the 1st or 2nd) moves to between the one
     * before it and now, so this month's gifts are always there.
     */
    private static function clock(Carbon $month): Closure
    {
        $last = $month->copy()->utc();

        return function (Carbon $planned) use (&$last): Carbon {
            $now = now()->utc();
            $last = $planned->lte($now) ? $planned->copy()->utc() : $last->copy()->addSeconds(intdiv((int) $last->diffInSeconds($now), 3));

            return $last->copy();
        };
    }

    /** A moment this month, after its gifts and not in the future: in shop hours once there have been a few days. */
    private static function soFar(Carbon $gifts, Randomizer $random): Carbon
    {
        $now = now()->utc();
        $days = (int) $gifts->diffInDays($now);
        if ($days < 2) {
            return $gifts->copy()->addSeconds($random->getInt(0, max(0, (int) $gifts->diffInSeconds($now))));
        }

        return $gifts->copy()->setTimezone(config('fraud.timezone'))->addDays($random->getInt(0, $days - 1))->setTime($random->getInt(9, 19), $random->getInt(0, 59))->utc();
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
