<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantProduct;
use App\Models\Redemption;
use App\Services\Districts\DistrictRules;
use App\Services\Eligibility\MerchantCandidates;
use App\Services\Solvency\SolvencyCheck;
use App\Support\MerchantGroups;
use Database\Seeders\SandboxBuildingsSeeder;
use Database\Seeders\SandboxSecondDistrictSeeder as Second;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/**
 * The second demo district in the sandbox template (ADR 0047 step 4):
 * fictional, demo-only, inside its own boundary, and balanced.
 */
class SandboxSecondDistrictTest extends TestCase
{
    use RefreshDatabase, UsesSandboxes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandboxes();
    }

    public function test_the_template_has_two_demo_districts_with_their_own_organizations(): void
    {
        $this->startSandbox();

        $this->insideSandbox(function () {
            $this->assertSame(['golden-triangle', Second::SLUG], District::orderBy('id')->pluck('slug')->all());
            $this->assertSame([true, true], District::orderBy('id')->pluck('is_demo')->all());

            $second = District::where('slug', Second::SLUG)->firstOrFail();
            $this->assertSame(Second::BID_NAME, $second->bid->name);
            $employer = Employer::where('district_id', $second->id)->where('kind', 'employer')->sole();
            $this->assertSame(Second::EMPLOYER, $employer->name);
            $this->assertTrue($employer->is_demo);
            $this->assertSame(Second::EMPLOYEES, $employer->employees()->orderBy('id')->pluck('display_name')->all());

            // The demo buildings' own shops come after these (ADR 0062).
            $merchants = Merchant::where('district_id', $second->id)->whereNotIn('name', array_column(SandboxBuildingsSeeder::SHOPS, 0))->orderBy('id')->get();
            $this->assertSame(Second::merchantNames(), $merchants->pluck('name')->all());
            $this->assertSame(['food', 'shops', 'services'], $merchants->map(fn ($m) => MerchantGroups::groupOf($m->category))->all());
            foreach ($merchants as $merchant) {
                $this->assertTrue($merchant->is_demo);
                $this->assertNotNull($merchant->live_at);
                $count = MerchantProduct::where('merchant_id', $merchant->id)->count();
                $this->assertTrue($count >= 4 && $count <= 6, "{$merchant->name} has a short menu");
            }
            $this->assertSame([], array_diff(MerchantProduct::whereIn('merchant_id', $merchants->pluck('id'))->distinct()->pluck('tax_category')->all(),
                array_keys(config('tax.categories'))), 'Existing tax categories only');
            $this->assertSame([], array_diff($merchants->pluck('category')->unique()->all(), array_keys(config('fraud.category_ticket_ranges'))),
                'Existing merchant categories only, so the frozen fraud ranges apply');

            // Credits: one simulated purchase, one allowance each, no sales.
            $this->assertSame(Second::PURCHASE_CENTS - count(Second::EMPLOYEES) * Second::ALLOWANCE_CENTS, $employer->balanceCents());
            foreach ($employer->employees as $employee) {
                $this->assertSame(Second::ALLOWANCE_CENTS, $employee->balanceCents());
            }
            $this->assertSame(0, Redemption::whereIn('merchant_id', $merchants->pluck('id'))->count());

            $check = app(SolvencyCheck::class);
            $this->assertTrue($check->history()->passed(), 'Solvent at every moment');
            $this->assertTrue($check->now()->passes());
            $this->assertSame([], $check->recordsAgree(), 'Ledger and records agree');
        });
    }

    public function test_every_merchant_is_inside_its_own_district_and_the_boundaries_do_not_overlap(): void
    {
        $this->startSandbox();

        $this->insideSandbox(function () {
            $golden = District::where('slug', 'golden-triangle')->firstOrFail();
            $second = District::where('slug', Second::SLUG)->firstOrFail();

            foreach (Merchant::whereNotNull('district_id')->get() as $merchant) {
                $own = $merchant->district_id === $second->id ? $second : $golden;
                $other = $own->is($second) ? $golden : $second;
                $this->assertTrue(DistrictRules::isInside($own, $merchant->latitude, $merchant->longitude), "{$merchant->name} inside its district");
                $this->assertFalse(DistrictRules::isInside($other, $merchant->latitude, $merchant->longitude), "{$merchant->name} outside the other");
            }

            foreach (Second::BOUNDARY as [$lng, $lat]) {
                $this->assertFalse(DistrictRules::isInside($golden, $lat, $lng), 'A corner of the second district is outside the Golden Triangle');
            }
            foreach ($golden->outerRings() as $ring) {
                foreach ($ring as [$lng, $lat]) {
                    $this->assertFalse(DistrictRules::isInside($second, $lat, $lng), 'No Golden Triangle point is inside the second district');
                }
            }
            // The rectangle lies wholly east of the Golden Triangle's easternmost point.
            $east = max(array_map(fn ($p) => $p[0], array_merge(...$golden->outerRings())));
            $this->assertLessThan(min(array_column(Second::BOUNDARY, 0)), $east);
        });
    }

    public function test_the_names_are_fictional(): void
    {
        $candidates = array_map(fn ($c) => mb_strtolower($c['name']), MerchantCandidates::load());
        foreach ([...Second::merchantNames(), Second::EMPLOYER, Second::BID_NAME] as $name) {
            $this->assertNotContains(mb_strtolower($name), $candidates, "{$name} is not a real candidate business");
        }
        foreach (['noma', 'capitol riverfront', 'downtown', 'georgetown', 'mount vernon', 'golden triangle', 'dupont', 'logan'] as $real) {
            $this->assertStringNotContainsStringIgnoringCase($real, Second::DISTRICT_NAME);
        }
    }
}
