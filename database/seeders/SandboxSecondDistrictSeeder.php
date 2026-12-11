<?php

namespace Database\Seeders;

use App\Models\Bid;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantProduct;
use App\Services\CreditLedger;
use App\Services\Sandbox\SandboxTemplateBuilder;
use App\Services\Solvency\SolvencyCheck;
use App\Services\Solvency\SolvencyGuard;
use App\Support\SalesTax;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A second fictional demo district, for "Try it yourself" sandboxes only
 * (ADR 0047 step 4). It lets a visitor see that each BID sees only its own
 * district. The live site never gets it: run() refuses unless the default
 * connection is the sandbox template being built, and only
 * SandboxTemplateBuilder calls it (LiveSeedOneDistrictTest).
 *
 * Every name is made up: no real BID, neighborhood or business. The
 * boundary is a small rectangle around 14th and M St NW, clear of the
 * Golden Triangle. The merchants use existing categories only, so the frozen
 * Redemption Fraud Detection ranges apply to them as to any demo merchant.
 * History is one simulated purchase and one allowance per employee, through
 * the same CreditLedger calls as the demo seed; no sales.
 */
class SandboxSecondDistrictSeeder
{
    public const SLUG = 'larkspur-row';

    public const DISTRICT_NAME = 'Larkspur Row BID';

    public const BID_NAME = 'Larkspur Row';

    /** [longitude, latitude] corners, closed. */
    public const BOUNDARY = [[-77.0345, 38.9035], [-77.0285, 38.9035], [-77.0285, 38.9080], [-77.0345, 38.9080], [-77.0345, 38.9035]];

    public const EMPLOYER = 'Tallowbrook Partners';

    public const MONTHLY_ALLOWANCE_CENTS = 10000;

    public const PURCHASE_CENTS = 100000;

    public const ALLOWANCE_CENTS = 5000;

    /** The first is the sandbox employee login's wallet. */
    public const EMPLOYEES = ['Avery Lindqvist (demo)', 'Rowan Achebe (demo)', 'Sasha Pereira (demo)', 'Theo Marchetti (demo)'];

    /** key => [name, category, address, [latitude, longitude]]. The first is the merchant login's default. */
    public const MERCHANTS = [
        'cafe' => ['Kettlewhistle Café', 'cafe', '1400 block of M St NW', [38.90570, -77.03270]],
        'paper' => ['Mapleknot Paper Goods', 'retail', '1300 block of N St NW', [38.90680, -77.02990]],
        'barber' => ['Bramblecut Barbers', 'salon', '1300 block of M St NW', [38.90560, -77.03000]],
    ];

    /** Each merchant's menu: name, price in cents, description. Tax category = the merchant's default. */
    public const MENUS = [
        'cafe' => [
            ['Drip coffee', 350, null],
            ['Oat latte', 575, null],
            ['Scone', 395, 'Baked in the morning'],
            ['Egg sandwich', 750, null],
            ['Iced tea', 325, null],
        ],
        'paper' => [
            ['Greeting card', 600, null],
            ['Notebook', 1200, null],
            ['Pen set', 1500, null],
            ['Gift wrap', 500, null],
        ],
        'barber' => [
            ['Classic cut', 3800, null],
            ['Beard trim', 2000, null],
            ['Hot towel shave', 3500, null],
            ['Kids\' cut', 2500, 'Under 12'],
        ],
    ];

    /** @return list<string> */
    public static function merchantNames(): array
    {
        return array_column(self::MERCHANTS, 0);
    }

    public static function boundaryGeoJson(): string
    {
        return json_encode(['type' => 'FeatureCollection', 'features' => [[
            'type' => 'Feature', 'properties' => ['name' => self::DISTRICT_NAME],
            'geometry' => ['type' => 'Polygon', 'coordinates' => [self::BOUNDARY]],
        ]]], JSON_UNESCAPED_SLASHES);
    }

    public function run(): District
    {
        if (DB::getDefaultConnection() !== SandboxTemplateBuilder::CONNECTION) {
            throw new RuntimeException('The second demo district is for sandbox templates only. Nothing was seeded.');
        }

        $district = app(SolvencyGuard::class)->paused(fn () => $this->seed());

        $history = app(SolvencyCheck::class)->history();
        if (! $history->passed()) {
            throw new RuntimeException('The second demo district breaks the solvency rule. '.$history->summary());
        }

        return $district;
    }

    private function seed(): District
    {
        $geojson = self::boundaryGeoJson();
        $district = District::create([
            'name' => self::DISTRICT_NAME, 'slug' => self::SLUG, 'is_demo' => true,
            'boundary_geojson' => $geojson, 'boundary_sha256' => hash('sha256', $geojson),
            'description' => 'A fictional district for the sandbox only, around 14th and M St NW. Not a real BID or boundary.',
            'source_name' => 'Fictional boundary drawn for the sandbox; not a real district.',
            'source_url' => rtrim((string) config('app.url'), '/').'/sandbox',
            'source_edited_on' => '2026-12-11', 'retrieved_on' => '2026-12-11',
        ]);

        $bid = Bid::create(['name' => self::BID_NAME, 'city' => 'Washington, DC', 'district_id' => $district->id]);
        $employer = Employer::create([
            'bid_id' => $bid->id, 'district_id' => $district->id, 'name' => self::EMPLOYER,
            'monthly_allowance_cents' => self::MONTHLY_ALLOWANCE_CENTS, 'staff_count' => 30,
        ]);
        $employees = collect(self::EMPLOYEES)->map(fn ($name) => Employee::create(['employer_id' => $employer->id, 'display_name' => $name]));

        $merchants = collect(self::MERCHANTS)->map(fn ($m) => Merchant::create([
            'bid_id' => $bid->id, 'name' => $m[0], 'category' => $m[1], 'address' => $m[2],
            'district_id' => $district->id, 'latitude' => $m[3][0], 'longitude' => $m[3][1],
            'district_approved_at' => now(), 'live_at' => now(),
        ]));
        self::seedMenus($merchants);

        $ledger = app(CreditLedger::class);
        $at = Carbon::now()->subDays(3);
        $ledger->purchase($employer, self::PURCHASE_CENTS, 'Invoice TBP-'.$at->format('Y-m'), $at->copy());
        foreach ($employees as $employee) {
            $ledger->allocate($employer, $employee, self::ALLOWANCE_CENTS, $at->copy()->addHour());
        }

        return $district;
    }

    /** @param  Collection<string, Merchant>  $merchants */
    private static function seedMenus(Collection $merchants): void
    {
        foreach (self::MENUS as $key => $products) {
            foreach ($products as $position => [$name, $cents, $description]) {
                MerchantProduct::create([
                    'merchant_id' => $merchants[$key]->id, 'name' => $name, 'price_cents' => $cents,
                    'description' => $description, 'position' => $position,
                    'tax_category' => SalesTax::defaultFor($merchants[$key]),
                ]);
            }
        }
    }
}
