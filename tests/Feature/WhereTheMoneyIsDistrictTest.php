<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Services\Solvency\DistrictFunds;
use App\Services\Solvency\SolvencyCheck;
use App\Support\Money;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\TwoTenants;
use Tests\TestCase;

/**
 * Where the Money Is with more than one district (ADR 0047 step 4, Finn's
 * decision): the platform admin's page is unchanged and platform-wide; a
 * BID admin sees only their district's customer funds and none of Local
 * Goods' own rows.
 */
class WhereTheMoneyIsDistrictTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate, TwoTenants;

    /** Markup that only the platform view has: Local Goods' own money and the platform-wide check. */
    private const PLATFORM_ONLY = ['data-operating-funds', 'data-account="operating"', 'data-customer-funds', 'data-stripe-backed',
        'id="sweep"', 'id="solvency-check"', 'Local Goods Operating', 'Money in hand', 'data-earned'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();
    }

    public function test_the_platform_admins_page_is_unchanged_and_platform_wide(): void
    {
        $now = app(SolvencyCheck::class)->now();
        $html = $this->actingAs($this->signIn(Role::PlatformAdmin))->get(route('money'))->assertOk()->getContent();

        $this->assertStringContainsString('data-customer-funds>'.Money::format($now->customerFundsCents()).'<', $html);
        foreach ([$now->employerCents, $now->employeeCents, $now->merchantCents, $now->heldPendingCents()] as $cents) {
            $this->assertStringContainsString('class="tabular">'.Money::format($cents).'</td>', $html);
        }
        $this->assertStringContainsString('data-operating-funds>'.Money::format($now->operatingCents).'<', $html);
        foreach (['id="sweep"', 'id="solvency-check"', 'data-account="operating"'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
        $this->assertStringNotContainsString('data-district-funds', $html);
    }

    public function test_each_bid_admin_sees_only_its_districts_figures_and_no_platform_row(): void
    {
        $funds = app(DistrictFunds::class);

        foreach (['A' => 'B', 'B' => 'A'] as $tenant => $other) {
            $district = $this->districtOf($tenant);
            $mine = $funds->for($district);
            $html = $this->actingAs($this->tenantUser($tenant, Role::BidAdmin))->get(route('money'))->assertOk()->getContent();

            $this->assertStringContainsString("This is {$district->name}'s view", $html);
            $this->assertStringContainsString('data-district-total>'.Money::format($mine['total_cents']).'<', $html);
            foreach (['employers' => 'employer_cents', 'employees' => 'employee_cents', 'merchants' => 'merchant_cents', 'held' => 'held_cents'] as $attr => $key) {
                $this->assertStringContainsString("data-district-{$attr}>".Money::format($mine[$key]).'<', $html, "{$tenant}: {$key}");
            }
            foreach (self::PLATFORM_ONLY as $part) {
                $this->assertStringNotContainsString($part, $html, "{$tenant} sees a platform row: {$part}");
            }
            // No row, name or district of the other tenant.
            foreach (self::markerPatterns($other) as $pattern) {
                $this->assertSame(0, preg_match($pattern, $html), "{$tenant} sees {$other}'s rows");
            }
            $this->assertStringNotContainsString($this->districtOf($other)->name, $html);
        }
    }

    public function test_the_district_figures_are_the_platform_figures_split_by_district(): void
    {
        $now = app(SolvencyCheck::class)->now();
        $a = app(DistrictFunds::class)->for($this->districtOf('A'));
        $b = app(DistrictFunds::class)->for($this->districtOf('B'));

        // Every employer and merchant in this fixture belongs to one of the two districts.
        $this->assertSame(0, Employer::whereNull('district_id')->count() + Merchant::whereNull('district_id')->count());
        $this->assertSame($now->employerCents, $a['employer_cents'] + $b['employer_cents']);
        $this->assertSame($now->employeeCents, $a['employee_cents'] + $b['employee_cents']);
        $this->assertSame($now->merchantCents, $a['merchant_cents'] + $b['merchant_cents']);
        $this->assertSame($now->heldRedemptionsCents, $a['held_cents'] + $b['held_cents']);
        $this->assertSame($now->heldRedemptions, $a['held_count'] + $b['held_count']);
        $this->assertGreaterThan(0, $b['held_count'], 'Tenant B has a held payment');

        // B's figures are B's own accounts, read straight from their balances.
        $employer = $this->tenants['B']['employer'];
        $this->assertSame(max(0, $employer->balanceCents()), $b['employer_cents']);
        $this->assertSame(Employee::where('employer_id', $employer->id)->get()->sum(fn ($e) => max(0, $e->balanceCents())), $b['employee_cents']);
    }

    public function test_judges_still_see_the_platform_words_only_page(): void
    {
        $html = $this->actingAs($this->signIn(Role::Judge))->get(route('money'))->assertOk()->getContent();

        $this->assertStringContainsString('data-operating-funds="hidden"', $html);
        $this->assertStringNotContainsString('data-district-funds', $html);
    }

    private function districtOf(string $tenant): District
    {
        return $tenant === 'B' ? $this->tenants['B']['district'] : District::where('slug', 'golden-triangle')->firstOrFail();
    }
}
