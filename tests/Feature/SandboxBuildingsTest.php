<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditAllocation;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Invitation;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\Buildings\AllBuildings;
use App\Services\Districts\DistrictRules;
use App\Services\Reports\EmployerReport;
use App\Services\Reports\Period;
use App\Services\Sandbox\Sandbox;
use App\Services\Sandbox\SandboxFiles;
use App\Services\Sandbox\SandboxRoutes;
use App\Services\Sandbox\SandboxTemplateBuilder;
use App\Services\Solvency\SolvencyCheck;
use App\Support\Confirmations;
use Database\Seeders\SandboxBuildingsSeeder;
use Database\Seeders\SandboxSecondDistrictSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesSandboxes;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * The two demo buildings (ADR 0062): one with figures to show, one too small
 * to show them, inside a sandbox, where only the daily wait is skipped.
 */
class SandboxBuildingsTest extends TestCase
{
    use RefreshDatabase, UsesSandboxes;

    private const TABLES = ['districts', 'bids', 'employers', 'employees', 'merchants', 'merchant_products', 'redemptions', 'credit_allocations', 'credit_purchases', 'credit_ledger_entries', 'merchant_payouts', 'users', 'organization_memberships', 'invitations'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandboxes();
    }

    /** Runs the seeder once more onto today's template, as if it were built at $at, and then $look on that file. */
    private function seedAgainAt(string $at, callable $look): void
    {
        Carbon::setTestNow(Carbon::parse($at, 'America/New_York'));
        $main = DB::getDefaultConnection();
        copy(self::template(), $file = $this->sandboxDir.'/again.sqlite');
        config(['database.connections.'.SandboxTemplateBuilder::CONNECTION => Sandbox::connectionConfig($file)]);
        DB::setDefaultConnection(SandboxTemplateBuilder::CONNECTION);
        try {
            // The first run's logins make room for the second's.
            DB::table('users')->where('email', 'like', 'resident%')->orWhere('email', 'like', 'building_manager%')->update(['email' => DB::raw("'first-' || email")]);
            DB::table('invitations')->update(['email' => DB::raw("'first-' || email")]);
            $rows = fn () => collect(self::TABLES)->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->keyBy('id')->map(fn ($row) => (array) $row)->all()])->all();
            $before = $rows();
            $manager = User::factory()->withoutMembership()->create(['email' => SandboxRoutes::email('building_manager')]);
            (new SandboxBuildingsSeeder)->run(District::where('slug', SandboxSecondDistrictSeeder::SLUG)->firstOrFail(), $manager);
            $look(Employer::where('name', SandboxBuildingsSeeder::LARGER)->latest('id')->firstOrFail(), Employer::where('name', SandboxBuildingsSeeder::SMALLER)->latest('id')->firstOrFail(), $before, $rows());
        } finally {
            DB::purge(SandboxTemplateBuilder::CONNECTION);
            DB::setDefaultConnection($main);
        }
    }

    public function test_one_building_shows_its_figures_and_the_other_says_why_not(): void
    {
        $this->startSandbox();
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

    public function test_the_building_manager_lands_on_the_larger_building_and_the_other_is_one_click_away(): void
    {
        $this->startSandbox();
        $this->switchRole('building_manager')->assertRedirect(route('building.home'));
        $home = $this->sandboxGet('/building')->assertOk()->assertSee('Building · '.SandboxBuildingsSeeder::LARGER)->assertSee('Spend where you live.')->assertDontSee('Spend where you work.')
            ->assertSee('data-latest-month="shown"', false)->assertSee('See the September report')->getContent();
        $this->assertMatchesRegularExpression('/In September 2026, \d+ of 25 residents spent \$[\d,.]+ at 5 independent shops\./', $home);
        $this->assertSame(1, preg_match('/name="membership_id" value="(\d+)"/', $home, $other));

        $this->sandboxPost(route('choose.store'), ['membership_id' => $other[1]])->assertRedirect();
        $this->sandboxGet('/building')->assertOk()->assertSee('Building · '.SandboxBuildingsSeeder::SMALLER)
            ->assertSee('There is no spending figure for September 2026. '.EmployerReport::SMALL_BUILDING)->assertSee('data-latest-month="hidden"', false);
        $this->sandboxGet('/building/reports')->assertOk()->assertSee(SandboxBuildingsSeeder::SMALLER)->assertSee(EmployerReport::SMALL_BUILDING);
    }

    public function test_the_landing_button_starts_a_sandbox_as_the_manager(): void
    {
        $this->sandboxPost(route('sandbox.start'), ['as' => 'building_manager'])->assertRedirect(route('building.home'));
        $this->sandboxGet('/building')->assertOk()->assertSee('Building · '.SandboxBuildingsSeeder::LARGER)
            ->assertSee('<span class="sr-only">Switch to </span>Building manager<span class="sr-only"> (current)</span>', false);
        // Any other word starts the usual way.
        $this->sandboxPost(route('sandbox.start'), ['as' => 'reviewer', 'confirmed' => Confirmations::START_SANDBOX_OVER])->assertRedirect(route('sandbox.home'));
    }

    public function test_the_role_bar_follows_the_buildings_and_leaves_them_with_the_district(): void
    {
        $this->startSandbox();
        $this->switchRole('resident')->assertRedirect(route('resident.wallet'));
        $this->sandboxGet('/wallet')->assertOk()->assertSee('Resident')->assertSee(SandboxBuildingsSeeder::LARGER)
            ->assertSee('<span class="sr-only">Switch to </span>Resident<span class="sr-only"> (current)</span>', false)
            ->assertSee('Larkspur Row BID<span class="sr-only"> (current)</span>', false);

        // The buildings are only in Larkspur Row: the other district gives the closest usual role.
        $this->sandboxPost(route('sandbox.district'), ['district' => config('districts.default_slug')])->assertRedirect(route('employee.wallet'));
        $this->switchRole('building_manager');
        $this->sandboxPost(route('sandbox.district'), ['district' => SandboxSecondDistrictSeeder::SLUG])->assertRedirect(route('building.home'));
        $this->sandboxPost(route('sandbox.district'), ['district' => config('districts.default_slug')])->assertRedirect(route('employer.dashboard'));
    }

    public function test_the_two_minute_path(): void
    {
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(5, 'clear'));
        $this->startSandbox();
        $step = SandboxRoutes::BUILDING_STEPS;
        $this->sandboxGet(route('sandbox.home'))->assertOk()->assertSee('For a residential building')->assertSee('1. Give a move-in gift')->assertSee('3. Open the building');

        $this->sandboxPost(route('sandbox.role'), ['role' => 'building_manager', 'step' => $step])->assertRedirect(route('building.give'));
        [$wren, $shop] = $this->insideSandbox(fn () => [Employee::where('display_name', SandboxBuildingsSeeder::RESIDENT)->firstOrFail(), Merchant::where('name', SandboxBuildingsSeeder::SHOPS[0][0])->firstOrFail()]);
        $this->assertSame(['monthly'], $this->insideSandbox(fn () => CreditAllocation::where('employee_id', $wren->id)->toBase()->pluck('occasion')->all()), 'No move-in gift yet');
        $this->sandboxGet(route('building.give'))->assertOk()->assertSee($this->insideSandbox(fn () => $wren->publicLabel()));
        $gift = ['occasion' => 'move_in', 'who' => 'some', 'resident_ids' => [$wren->id]];
        $check = $this->sandboxPost(route('building.give.preview'), $gift)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="seen" value="([^"]+)"/', $check, $seen));
        $this->sandboxPost(route('building.give.store'), $gift + ['seen' => $seen[1]])->assertSessionHasNoErrors()->assertSessionHas('status');

        $before = $this->report();
        $this->sandboxPost(route('sandbox.role'), ['role' => 'resident', 'step' => $step + 1])->assertRedirect(route('resident.wallet'));
        $this->sandboxGet('/wallet')->assertOk()->assertSee('data-own-month', false)->assertSee('<dd class="mt-1 text-2xl font-bold tabular" data-own-spent>$8.50</dd>', false);
        $this->sandboxPost(route('employee.redeem'), ['merchant_id' => $shop->id, 'amount' => '12.00'])->assertSessionHasNoErrors();
        $this->sandboxGet('/employee')->assertRedirect(route('resident.wallet'));
        $this->sandboxGet('/wallet')->assertSee('data-own-spent>$20.50</dd>', false);

        $this->sandboxPost(route('sandbox.role'), ['role' => 'building_manager', 'step' => $step + 2])->assertRedirect(route('building.reports', ['period' => '2026-10']));
        $this->assertSame($before + 1200, $this->report(), 'The payment just made is in this month\'s report');
    }

    private function report(): int
    {
        return $this->insideSandbox(function () {
            $report = new EmployerReport(Employer::where('name', SandboxBuildingsSeeder::LARGER)->firstOrFail(), true);

            return (int) $report->figures($report->choices()[0])['spent'];
        });
    }

    public function test_who_has_a_login_fits_what_they_did(): void
    {
        $this->startSandbox();
        $this->insideSandbox(function () {
            $spent = Redemption::whereIn('employee_id', Employee::whereIn('employer_id', Employer::where('kind', 'building')->select('id'))->select('id'))->distinct()->pluck('employee_id');
            $this->assertCount(24, $spent, '20 and Wren in the larger building, 3 in the smaller');
            $this->assertSame(0, Employee::whereKey($spent)->whereNull('user_id')->count(), 'Nobody spent without a login');
            foreach (Employer::where('kind', 'building')->get() as $building) {
                $without = $building->employees()->whereNull('user_id')->pluck('id');
                $invited = Invitation::open()->whereIn('employee_id', $without)->count();
                $this->assertSame([1, $building->name === SandboxBuildingsSeeder::LARGER ? 2 : 1], [$invited, $without->count() - $invited]);
                $firstGift = CreditAllocation::where('employer_id', $building->id)->min('allocated_at');
                $this->assertLessThan($firstGift, DB::table('organization_memberships')->where('organization_type', OrganizationMembership::TYPE_EMPLOYER)->where('organization_id', $building->id)->where('role', Role::EmployerAdmin->value)->min('created_at'), 'The manager was there before the first gifts');
                foreach ($building->employees()->whereNotNull('user_id')->with('user')->get() as $person) {
                    $first = CreditAllocation::where('employee_id', $person->id)->min('allocated_at');
                    $this->assertLessThanOrEqual($first, (string) $person->user->created_at->utc()->format('Y-m-d H:i:s'), $person->display_name);
                }
            }
        });
        $this->switchRole('building_manager');
        $this->sandboxGet('/building/residents')->assertOk()->assertSee('No login yet')->assertSee('Invite pending')->assertSee('Has a login');
    }

    /** @return array<string, array{string, string}> when the sandbox is opened, and the month its report covers */
    public static function days(): array
    {
        return [
            'just after midnight on the 1st' => ['2027-01-01 00:03', '2026-12'], 'later on the 1st' => ['2027-01-01 14:00', '2026-12'], 'the 2nd' => ['2027-01-02 05:30', '2026-12'],
            'before the 5th' => ['2027-01-04 10:00', '2026-12'], 'the middle' => ['2027-01-15 10:00', '2026-12'], 'the last day' => ['2027-01-31 23:50', '2026-12'], 'clocks change' => ['2027-04-01 00:01', '2027-03'],
        ];
    }

    #[DataProvider('days')]
    public function test_dates_follow_the_day_it_is_opened_and_it_only_adds_rows(string $at, string $lastMonth): void
    {
        $this->seedAgainAt($at, function (Employer $larger, Employer $smaller, array $before, array $after) {
            foreach ($before as $table => $rows) {
                $this->assertSame($rows, array_intersect_key($after[$table], $rows), "{$table}: a row that was there changed");
            }
            $this->assertTrue(app(SolvencyCheck::class)->history()->passed());

            $month = now()->setTimezone('America/New_York')->startOfMonth();
            foreach ([$larger, $smaller] as $building) {
                $newest = Carbon::parse(CreditAllocation::where('employer_id', $building->id)->max('allocated_at'), 'UTC');
                $this->assertTrue($newest->gte($month) && $newest->lte(now()), $newest->toIso8601String());
                $this->assertSame(0, DB::table('credit_ledger_entries')->where('created_at', '>', now()->utc())->count(), 'Nothing in the future');
            }
            $spenders = Redemption::whereIn('employee_id', $larger->employees()->select('id'))->where('created_at', '>=', $month->copy()->utc())->distinct()->count('employee_id');
            $this->assertGreaterThanOrEqual(6, $spenders, 'Enough people this month for its report to show');
        });

        // Opened as a visitor would: the report covers last month, finished, and this month so far shows too.
        copy($this->sandboxDir.'/again.sqlite', app(SandboxFiles::class)->templatePath());
        $this->startSandbox();
        $this->insideSandbox(function () use ($lastMonth) {
            [$larger, $smaller] = array_map(fn (string $name) => new EmployerReport(Employer::where('name', $name)->latest('id')->firstOrFail(), true), [SandboxBuildingsSeeder::LARGER, SandboxBuildingsSeeder::SMALLER]);
            $this->assertSame([$lastMonth, true], [$larger->latestMonth()['period']->key, $larger->latestMonth()['shown']]);
            $this->assertSame([$lastMonth, false], [$smaller->latestMonth()['period']->key, $smaller->latestMonth()['shown']]);
            $this->assertStringStartsWith('Finished', $larger->for($larger->latestMonth()['period'], 'x')->status);
            $this->assertGreaterThan(0, $larger->figures($larger->choices()[0])['spent']);
            $this->assertNull($smaller->figures($smaller->choices()[0])['spent']);
        });
    }

    public function test_the_shops_are_inside_the_fictional_district(): void
    {
        $this->startSandbox();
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
