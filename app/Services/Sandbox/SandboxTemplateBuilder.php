<?php

namespace App\Services\Sandbox;

use App\Enums\OrganizationKind;
use App\Enums\Role;
use App\Enums\TaxCover;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\EmployeeGroups;
use App\Support\CurrentOrganization;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SandboxBuildingsSeeder;
use Database\Seeders\SandboxEarlierMonthsSeeder;
use Database\Seeders\SandboxSecondDistrictSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Builds today's sandbox template (ADR 0045): a brand-new SQLite file with
 * every migration and the same demo seed as a fresh install, plus one
 * sandbox login per role. Run by `sandbox:build-template` (postdeploy hook
 * and the scheduler), never during a web request.
 *
 * The default connection is pointed at the new file before anything runs,
 * and the cache at an in-memory store, so the build never queries the live
 * database or writes the live cache. It is written under a temporary name
 * and renamed when complete.
 */
class SandboxTemplateBuilder
{
    public const CONNECTION = 'sandbox_build';

    /**
     * Bumped when the template's contents change without a migration, so the
     * template file name changes and the scheduler builds a new one (2: the
     * second demo district, ADR 0047 step 4; 3: four earlier months for the
     * reports, ADR 0060; 4: two example groups, ADR 0061; 5: two residential
     * buildings, ADR 0062).
     */
    public const CONTENT_VERSION = 6;

    /** Example groups with their own monthly amount (ADR 0061): name => [cents, how many people]. Fictional; never Jordan. */
    public const GROUPS = ['Interns' => [7500, 4], 'Front Desk' => [20000, 3]];

    /** Fictional names for the sandbox logins (the live demo names come from settings). */
    private const USERS = [
        'employer' => 'Alex Morgan',
        'employee' => 'Jordan Rivera',
        'merchant' => 'Priya Natarajan',
        'bid_admin' => 'Sam Taylor',
        'reviewer' => 'Riley Chen',
    ];

    /** The second demo district's logins (ADR 0047 step 4), fictional too. */
    private const SECOND_DISTRICT_USERS = [
        'employer' => 'Dana Whitfield',
        'employee' => 'Avery Lindqvist',
        'merchant' => 'Marisol Ibarra',
        'bid_admin' => 'Kofi Mensah',
    ];

    /** Who runs the two demo residential buildings (ADR 0062). */
    private const BUILDING_MANAGER = 'Imani Castellane';

    public function __construct(private SandboxFiles $files) {}

    /** @return array{path: string, built: bool, seconds: float, bytes: int} */
    public function build(bool $force = false): array
    {
        $target = $this->files->templatePath();
        if (! $force && is_file($target)) {
            return ['path' => $target, 'built' => false, 'seconds' => 0.0, 'bytes' => (int) filesize($target)];
        }

        $started = microtime(true);
        $tmp = $target.'.tmp-'.Str::random(8);
        touch($tmp);

        $mainConnection = DB::getDefaultConnection();
        $mainCache = config('cache.default');
        config(['database.connections.'.self::CONNECTION => Sandbox::connectionConfig($tmp)]);

        try {
            DB::setDefaultConnection(self::CONNECTION);
            Cache::setDefaultDriver('array');

            $output = new BufferedOutput;
            if (Artisan::call('migrate', ['--database' => self::CONNECTION, '--force' => true], $output) !== 0) {
                throw new RuntimeException('Migrating the sandbox template failed: '.$output->fetch());
            }

            DB::transaction(function () {
                (new DatabaseSeeder)->run();
                (new SandboxEarlierMonthsSeeder)->run();
                $this->addSandboxLogins();
                $this->addExampleGroups();
                $this->addSecondDistrict($second = (new SandboxSecondDistrictSeeder)->run());
                // Last, so every row before it keeps its number.
                $this->addBuildings($second);
                $this->chooseWhoCoversTheTax();
                $this->ensureDemoOnly();
            });
        } catch (Throwable $e) {
            @unlink($tmp);
            throw $e;
        } finally {
            DB::purge(self::CONNECTION);
            DB::setDefaultConnection($mainConnection);
            Cache::setDefaultDriver($mainCache);
            config()->offsetUnset('database.connections.'.self::CONNECTION);
        }

        @chmod($tmp, 0660);
        if (! @rename($tmp, $target)) {
            @unlink($tmp);
            throw new RuntimeException('The sandbox template could not be saved.');
        }

        return ['path' => $target, 'built' => true, 'seconds' => round(microtime(true) - $started, 2), 'bytes' => (int) filesize($target)];
    }

    /**
     * One login per role. No password anyone knows (not even a valid hash),
     * and the sandbox guard refuses passwords anyway. The employee runs the
     * first seeded wallet and the merchant runs the demo merchant, as on live.
     */
    private function addSandboxLogins(): void
    {
        $now = now();
        $ids = [];
        foreach (array_keys(self::USERS) as $key) {
            $ids[$key] = DB::table('users')->insertGetId([
                'name' => self::USERS[$key],
                'email' => SandboxRoutes::email($key),
                'password' => '!sandbox-login-has-no-password',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // The demo world only (ADR 0047 step 3): the demo employer's first wallet and the demo merchant.
        $demoEmployer = CurrentOrganization::demoEmployer() ?? throw new RuntimeException('The demo employer is missing.');
        $employee = $demoEmployer->employees()->orderBy('id')->firstOrFail();
        $employee->update(['user_id' => $ids['employee']]);
        $merchant = Merchant::where('is_demo', true)->where('district_id', $demoEmployer->district_id)
            ->where('name', config('demo.accounts.merchant.business'))->firstOrFail();
        $merchant->update(['user_id' => $ids['merchant']]);

        // Every sandbox login's membership (ADR 0047), as the demo logins have on live.
        foreach ([
            'employer' => $demoEmployer,
            'employee' => $employee->employer,
            'merchant' => $merchant,
            'bid_admin' => CurrentOrganization::demoDistrict() ?? throw new RuntimeException('The demo district is missing.'),
            'reviewer' => null,
        ] as $key => $organization) {
            OrganizationMembership::ensure(User::findOrFail($ids[$key]), SandboxRoutes::ROLES[$key][1], $organization);
        }

        if (DB::table('users')->where('is_reviewer', true)->exists()) {
            throw new RuntimeException('A sandbox template must not contain reviewer accounts.');
        }
    }

    /** Two groups for HR to look at, with the last people on the roster in them: the first ones stay on the standard amount. */
    private function addExampleGroups(): void
    {
        $employer = CurrentOrganization::demoEmployer() ?? throw new RuntimeException('The demo employer is missing.');
        $by = User::where('email', SandboxRoutes::email('employer'))->firstOrFail();
        $people = $employer->employees()->whereNull('left_at')->whereNotIn('display_name', config('demo_activity.excluded_employees'))->orderByDesc('id')->pluck('id');
        $groups = app(EmployeeGroups::class);
        foreach (self::GROUPS as $name => [$cents, $count]) {
            $groups->move($employer, $people->splice(0, $count)->values()->all(), $groups->add($employer, $name, $cents, $by), $by);
        }
    }

    /**
     * The second demo district's four logins (ADR 0047 step 4), each with its
     * membership: its HR admin and first employee at its employer, its
     * merchant login at its first merchant, its BID admin in the district.
     */
    private function addSecondDistrict(District $district): void
    {
        $employer = Employer::where('district_id', $district->id)->orderBy('id')->firstOrFail();
        $employee = $employer->employees()->orderBy('id')->firstOrFail();
        $merchant = Merchant::where('district_id', $district->id)->where('name', SandboxSecondDistrictSeeder::merchantNames()[0])->firstOrFail();

        $now = now();
        foreach (self::SECOND_DISTRICT_USERS as $key => $name) {
            $user = User::findOrFail(DB::table('users')->insertGetId([
                'name' => $name,
                'email' => SandboxRoutes::email($key, $district->slug),
                'password' => '!sandbox-login-has-no-password',
                'created_at' => $now,
                'updated_at' => $now,
            ]));
            $organization = match ($key) {
                'employer' => $employer,
                'employee' => $employer,
                'merchant' => $merchant,
                'bid_admin' => $district,
            };
            if ($key === 'employee') {
                $employee->update(['user_id' => $user->id]);
            }
            if ($key === 'merchant') {
                $merchant->update(['user_id' => $user->id]);
            }
            OrganizationMembership::ensure($user, SandboxRoutes::ROLES[$key][1], $organization);
        }
    }

    /** Two residential buildings in the second demo district, their manager and the Resident login (ADR 0062). */
    private function addBuildings(District $district): void
    {
        $manager = User::findOrFail(DB::table('users')->insertGetId([
            'name' => self::BUILDING_MANAGER, 'email' => SandboxRoutes::email('building_manager'),
            'password' => '!sandbox-login-has-no-password', 'created_at' => now(), 'updated_at' => now(),
        ]));
        (new SandboxBuildingsSeeder)->run($district, $manager);
    }

    /** The sample gifts have a choice, so the payroll pages look complete (ADR 0065). A building's never have one. */
    private function chooseWhoCoversTheTax(): void
    {
        DB::table('credit_allocations')->whereNull('tax_cover')
            ->whereIn('employer_id', DB::table('employers')->where('kind', OrganizationKind::Employer->value)->select('id'))
            ->update(['tax_cover' => TaxCover::Employee->value]);
    }

    /** Sandboxes stay demo-only (ADR 0047 §7): a template never holds a real district, BID, employer or merchant. */
    private function ensureDemoOnly(): void
    {
        foreach (['districts', 'bids', 'employers', 'merchants'] as $table) {
            if (DB::table($table)->where('is_demo', false)->exists()) {
                throw new RuntimeException("A sandbox template must hold demo rows only: {$table} has a real one.");
            }
        }
    }
}
