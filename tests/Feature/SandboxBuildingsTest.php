<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\User;
use App\Services\Buildings\AllBuildings;
use App\Services\Districts\DistrictRules;
use App\Services\Reports\EmployerReport;
use App\Services\Reports\Period;
use App\Services\Sandbox\Sandbox;
use App\Services\Sandbox\SandboxFiles;
use App\Services\Sandbox\SandboxRoutes;
use App\Services\Sandbox\SandboxTemplateBuilder;
use App\Services\Solvency\SolvencyCheck;
use Database\Seeders\SandboxBuildingsSeeder;
use Database\Seeders\SandboxSecondDistrictSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/**
 * The two demo buildings (ADR 0062): one with figures to show, one too small
 * to show them, inside a sandbox, where only the daily wait is skipped.
 */
class SandboxBuildingsTest extends TestCase
{
    use RefreshDatabase, UsesSandboxes;

    /** @var array<string, array<string, mixed>> table => rows before the seeder ran */
    private array $before = [];

    private const TABLES = ['districts', 'bids', 'employers', 'employees', 'merchants', 'redemptions', 'credit_allocations', 'credit_purchases', 'credit_ledger_entries', 'merchant_payouts', 'users', 'organization_memberships'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandboxes();
        $path = app(SandboxFiles::class)->templatePath();
        $main = DB::getDefaultConnection();
        config(['database.connections.'.SandboxTemplateBuilder::CONNECTION => Sandbox::connectionConfig($path)]);
        DB::setDefaultConnection(SandboxTemplateBuilder::CONNECTION);
        try {
            foreach (self::TABLES as $table) {
                $this->before[$table] = DB::table($table)->orderBy('id')->get()->keyBy('id')->map(fn ($row) => (array) $row)->all();
            }
            $manager = User::factory()->withoutMembership()->create(['name' => 'Imani Castellane', 'email' => 'building-manager@sandbox.invalid']);
            (new SandboxBuildingsSeeder)->run(District::where('slug', SandboxSecondDistrictSeeder::SLUG)->firstOrFail(), $manager);
        } finally {
            DB::purge(SandboxTemplateBuilder::CONNECTION);
            DB::setDefaultConnection($main);
        }
        $this->startSandbox();
    }

    public function test_one_building_shows_its_figures_and_the_other_says_why_not(): void
    {
        $this->insideSandbox(function () {
            [$larger, $smaller] = [Employer::where('name', SandboxBuildingsSeeder::LARGER)->firstOrFail(), Employer::where('name', SandboxBuildingsSeeder::SMALLER)->firstOrFail()];
            $all = new AllBuildings(collect([$larger, $smaller]));
            foreach (array_filter($all->choices(), fn (Period $p) => ! $p->quarter && $p->start->gte(now()->subMonths(4)->startOfMonth())) as $period) {
                [$one, $two] = array_column($all->for($period)['buildings'], 'values');
                $this->assertGreaterThan(0, $one['spent'], $period->key);
                $this->assertNull($two['spent'], $period->key.': fewer than 5 residents spent, also in a sandbox');
                $this->assertSame([SandboxBuildingsSeeder::SMALLER], $all->for($period)['left_out']);
                if ($period->isOpen(now())) {
                    $this->assertSame($one['spent'], $one['paid'], 'Every shop was paid before the 5th');
                    $this->assertNotSame([], $all->for($period)['kinds']);
                }
            }
            $report = (new EmployerReport($smaller, true));
            $this->assertStringContainsString(EmployerReport::SMALL_BUILDING, json_encode($report->for($report->choices()[0], 'x')->sections, JSON_UNESCAPED_SLASHES));
        });
    }

    public function test_the_switch_button_opens_the_managers_other_building(): void
    {
        $this->switchRole('employer');
        // Until buildings have their own role in the sandbox, its HR login stands in for their manager.
        $this->insideSandbox(function () {
            $hr = User::where('email', SandboxRoutes::email('employer'))->value('id');
            $manager = User::where('email', 'building-manager@sandbox.invalid')->value('id');
            DB::table('organization_memberships')->where('user_id', $hr)->update(['revoked_at' => now()]);
            DB::table('organization_memberships')->where('user_id', $manager)->update(['user_id' => $hr]);
        });
        $this->switchRole('employer');
        $home = $this->sandboxGet('/building')->assertOk()->assertSee('Building · '.SandboxBuildingsSeeder::LARGER)->getContent();
        $this->assertSame(1, preg_match('/name="membership_id" value="(\d+)"/', $home, $other));

        $this->sandboxPost(route('choose.store'), ['membership_id' => $other[1]])->assertRedirect();
        $this->sandboxGet('/building')->assertOk()->assertSee('Building · '.SandboxBuildingsSeeder::SMALLER);
        $this->sandboxGet('/building/reports')->assertOk()->assertSee(SandboxBuildingsSeeder::SMALLER)->assertSee(EmployerReport::SMALL_BUILDING);
    }

    public function test_it_only_adds_rows_and_the_money_still_adds_up(): void
    {
        $this->insideSandbox(function () {
            $this->assertTrue(app(SolvencyCheck::class)->history()->passed());
            foreach ($this->before as $table => $rows) {
                $now = DB::table($table)->whereIn('id', array_keys($rows))->orderBy('id')->get()->keyBy('id')->map(fn ($row) => (array) $row)->all();
                // Starting the sandbox signed someone in: those two times are not the seeder's.
                $same = fn (array $all) => array_map(fn (array $row) => array_diff_key($row, ['first_login_at' => 1, 'last_seen_at' => 1]), $all);
                $this->assertSame($same($rows), $same($now), "{$table}: a row that was there changed");
            }
        });
    }

    public function test_the_shops_are_inside_the_fictional_district(): void
    {
        $this->insideSandbox(function () {
            foreach (SandboxBuildingsSeeder::SHOPS as [$name]) {
                $shop = Merchant::where('name', $name)->firstOrFail();
                $this->assertTrue((bool) $shop->is_demo);
                $this->assertTrue(Merchant::takingSales()->whereKey($shop->id)->exists(), $name);
                $this->assertTrue(DistrictRules::isInside($shop->district, (float) $shop->latitude, (float) $shop->longitude), $name);
            }
        });
    }
}
