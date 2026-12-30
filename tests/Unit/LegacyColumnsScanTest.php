<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Retiring users.role, employers.bid_id and merchants.bid_id (ADR 0047
 * step 11). Replaces ActingRoleScanTest. Two scans; each fails on a new hit
 * and on a listed entry that no longer matches (a stale entry).
 *
 * 1. Reads of a user's stored role: `->role` (not followed by `(`) in app/,
 *    routes/ and resources/views. A membership's or an invitation's own role
 *    is a different column: those files are in OTHER_ROLE_COLUMNS for good.
 *    users.role is read nowhere.
 *
 * 2. Every touch of the three columns, everywhere code lives (app, routes,
 *    views, seeders, factories, scripts, config, tests; not migrations):
 *    `bid_id`, a users query or users write naming 'role', a forceFill/
 *    forceCreate with 'role', a bid() relation on Employer or Merchant, an
 *    `$employer->bid`/`$merchant->bid` read, and any LegacyColumns:: call
 *    (part A's rollback writes, removed with the class in part B). Expected =
 *    TEMPORARY (empty since part B dropped the columns) + OTHER_BID_COLUMNS
 *    and HISTORICAL_SCHEMAS (for good).
 */
class LegacyColumnsScanTest extends TestCase
{
    /** A user's stored role: `->role` not followed by `(` or a word character, on a variable that isn't a membership. */
    private const READ_PATTERN = '/(?<!\$m|\$membership|\$current|\$r|\$m\?|\$current\?|first\(\))->role(?![\w(])/';

    /** file => [reads, why]: a `->role` that is another table's role column, never users.role. */
    private const OTHER_ROLE_COLUMNS = [
        'app/Models/Invitation.php' => [2, 'An invitation\'s own role, in words (roleLabel()).'],
        'app/Models/OrganizationMembership.php' => [4, 'A membership\'s own role: its words and where it lands.'],
        'app/Models/User.php' => [1, 'accountType(): the default membership\'s own role.'],
        'app/Http/Controllers/BidAdmin/PeopleController.php' => [1, 'A removed membership\'s own role, in the flash message.'],
        'app/Services/Sandbox/SandboxRoutes.php' => [1, 'keyFor(): the current membership\'s own role.'],
        'app/Support/Confirmations.php' => [1, 'An invitation\'s own role: a BID admin invite asks for the password.'],
        'app/Services/Invitations/Invitations.php' => [10, 'An invitation\'s or removed membership\'s own role.'],
        'app/Services/Memberships/RevokeMembership.php' => [5, 'The locked membership row\'s own role ($row).'],
        'resources/views/employer/people.blade.php' => [1, 'A membership\'s own role ($row[\'membership\']).'],
        'resources/views/bid-admin/people.blade.php' => [1, 'A membership\'s own role ($row[\'membership\']).'],
        'resources/views/invitations/partials/pending.blade.php' => [1, 'An invitation\'s own role, in the pending list.'],
        'resources/views/invite/accept.blade.php' => [2, 'An invitation\'s own role, on the accept page.'],
        'resources/views/admin/shop-check.blade.php' => [1, 'The person who signed the application: owner or manager.'],
    ];

    /** Every touch of a retired column (see the class comment). */
    private const TOUCH_PATTERNS = [
        'bid_id' => '/\bbid_id\b/',
        'users query or write naming role' => '/(?:User::|table\(\s*[\'"]users[\'"]\s*\))[^;]*?[\'"]role[\'"]/s',
        'user forceFill/forceCreate with role' => '/(?:User::forceCreate|\$(?:user|u|holder|admin|reviewer)\w*->forceFill)\(\s*\[[^;]*?[\'"]role[\'"]\s*=>/s',
        'bid() relation on Employer or Merchant' => '/(?:Employer|Merchant)::with\(\s*\[?\s*[\'"]bid[\'"]|\$(?:employer|merchant|shop)\w*\??->bid\b(?!_)/i',
        'LegacyColumns:: call' => '/LegacyColumns::/',
    ];

    /** file => [hits, why]: partnerships.bid_id, a different column that stays. */
    private const OTHER_BID_COLUMNS = [
        'app/Models/Partnership.php' => [1, 'partnerships.bid_id (the partnership\'s BID) is not a retired column.'],
        'app/Services/Districts/PartnershipSettings.php' => [1, 'Writes partnerships.bid_id.'],
        'tests/Concerns/TwoTenants.php' => [1, 'Tenant B\'s partnership: partnerships.bid_id.'],
        'tests/Feature/PartnershipTest.php' => [2, 'partnerships.bid_id, in a raw insert and a model.'],
        'tests/Feature/FraudInputDistrictTest.php' => [1, 'A word that must never appear in the fraud AI input (a string checked, not a column touched).'],
    ];

    /**
     * file => [hits, why]: tests that roll the database back to an earlier
     * schema and write rows as they were then. Those schemas have the
     * columns (part B's down() puts them back), so these stay after part B.
     */
    private const HISTORICAL_SCHEMAS = [
        'tests/Concerns/RollsBackMigrations.php' => [4, 'withRetiredColumns()/withoutRetiredColumns(): the columns as they were before part B, for older migrations\' tests.'],
        'tests/Feature/DecisionsMigrationSafetyTest.php' => [1, 'A BID admin was users.role in the schema before memberships.'],
        'tests/Feature/DistrictsMigrationSafetyTest.php' => [1, 'Writes rows into the schema before the districts migration (ADR 0031).'],
        'tests/Feature/DropLegacyColumnsMigrationSafetyTest.php' => [14, 'Part B\'s own safety test: the columns after rolling it back, and how down() fills them.'],
        'tests/Feature/EmailDeliveryMigrationSafetyTest.php' => [1, 'Ignores users.role, which comes back when part B rolls back.'],
        'tests/Feature/EmployerSignupMigrationSafetyTest.php' => [10, 'employers.bid_id before and after step 8 made it nullable, and its rollback filling a missing one.'],
        'tests/Feature/IsDemoMigrationSafetyTest.php' => [1, 'Ignores bid_id, which comes back when part B rolls back.'],
        'tests/Feature/LedgerMigrationSafetyTest.php' => [3, 'Writes rows into the original ledger schema, where bid_id is required.'],
        'tests/Feature/MembershipsMigrationSafetyTest.php' => [1, 'The step-1 backfill reads users.role in the schema before memberships.'],
        'tests/Feature/MerchantDistrictsMigrationSafetyTest.php' => [14, 'merchants.bid_id before and after step 9 made it nullable, and its rollback filling a missing one.'],
        'tests/Feature/ReviewerFlagMigrationSafetyTest.php' => [2, 'Judges stored by users.role before users.is_reviewer existed (ADR 0047 step 11 part A).'],
        'tests/Feature/TwoStepSignInMigrationSafetyTest.php' => [1, 'Ignores users.role, which comes back when part B rolls back.'],
    ];

    /** Files not scanned: this test (it names the patterns) and the class that lists the allowlist. */
    private const SKIPPED = ['tests/Unit/LegacyColumnsScanTest.php'];

    /**
     * file => [hits, why]: part A's rollback writes (App\Support\LegacyColumns::ALLOWLIST).
     * Part B dropped the columns and deleted that class: nothing may touch them again.
     */
    private const TEMPORARY = [];

    public function test_users_role_is_read_nowhere(): void
    {
        $found = [];
        foreach (['app', 'routes', 'resources/views'] as $dir) {
            foreach (File::allFiles(base_path($dir)) as $file) {
                $count = preg_match_all(self::READ_PATTERN, $file->getContents());
                if ($count > 0) {
                    $found[$this->relative($file->getPathname())] = $count;
                }
            }
        }
        ksort($found);

        $expected = array_map(fn (array $entry) => $entry[0], self::OTHER_ROLE_COLUMNS);
        ksort($expected);

        $this->assertSame($expected, $found,
            'A new read of users.role (retired, ADR 0047 step 11): access uses hasRole()/actingRole(), '
            .'display uses User::accountType(). If it is another table\'s role column, list it in OTHER_ROLE_COLUMNS with why.');
    }

    public function test_the_retired_columns_are_touched_only_where_listed(): void
    {
        $found = [];
        foreach (['app', 'routes', 'resources/views', 'database/seeders', 'database/factories', 'scripts', 'config', 'tests'] as $dir) {
            foreach (File::allFiles(base_path($dir)) as $file) {
                $path = $this->relative($file->getPathname());
                if (in_array($path, self::SKIPPED, true)) {
                    continue;
                }
                $contents = $file->getContents();
                $count = 0;
                foreach (self::TOUCH_PATTERNS as $pattern) {
                    $count += preg_match_all($pattern, $contents);
                }
                if ($count > 0) {
                    $found[$path] = $count;
                }
            }
        }
        ksort($found);

        $expected = [];
        foreach ([self::TEMPORARY, self::OTHER_BID_COLUMNS, self::HISTORICAL_SCHEMAS] as $list) {
            foreach ($list as $path => [$hits]) {
                $expected[$path] = ($expected[$path] ?? 0) + $hits;
            }
        }
        ksort($expected);

        $this->assertSame($expected, $found,
            'users.role, employers.bid_id and merchants.bid_id are retired (ADR 0047 step 11). A new touch fails; '
            .'a listed one that is gone must come off its list.');
    }

    public function test_every_allowlist_entry_says_why(): void
    {
        foreach ([self::TEMPORARY, self::OTHER_ROLE_COLUMNS, self::OTHER_BID_COLUMNS, self::HISTORICAL_SCHEMAS] as $list) {
            foreach ($list as $path => [$hits, $why]) {
                $this->assertGreaterThan(0, $hits, $path);
                $this->assertGreaterThan(10, strlen($why), $path);
                $this->assertFileExists(base_path($path));
            }
        }
    }

    public function test_the_temporary_allowlist_is_empty_and_the_class_is_gone(): void
    {
        $this->assertSame([], self::TEMPORARY, 'Part B (ADR 0047 step 11) emptied it: the columns are gone');
        $this->assertFalse(class_exists('App\\Support\\LegacyColumns'), 'Part B\'s migration refuses while it exists');
    }

    public function test_the_patterns_see_what_they_should(): void
    {
        $touches = fn (string $code) => array_sum(array_map(fn ($p) => preg_match_all($p, $code), self::TOUCH_PATTERNS));

        $this->assertSame(1, preg_match_all(self::READ_PATTERN, '$user->role === Role::Employee'));
        $this->assertSame(1, preg_match_all(self::READ_PATTERN, 'auth()->user()?->role'));
        $this->assertSame(0, preg_match_all(self::READ_PATTERN, '$m->role === $x; $membership->role; $current?->role; $user->role(Role::X)'));

        $this->assertSame(1, $touches("Employer::create(['bid_id' => 1])"));
        $this->assertSame(1, $touches("User::where('role', Role::Judge)->get();"));
        $this->assertSame(1, $touches("User::query()\n    ->whereIn('role', ['judge'])->count();"));
        $this->assertSame(1, $touches("DB::table('users')->insert(['name' => 'x', 'role' => 'employee']);"));
        $this->assertSame(1, $touches("\$user->forceFill(['name' => 'x', 'role' => Role::Merchant]);"));
        $this->assertSame(1, $touches('$employer->bid->name'));
        $this->assertSame(1, $touches("Merchant::with('bid')->get();"));
        $this->assertSame(1, $touches('...LegacyColumns::rollbackRole(Role::Judge)'));

        $this->assertSame(0, $touches("OrganizationMembership::where('role', 'employee')->count();"));
        $this->assertSame(0, $touches("Invitation::forceCreate(['email' => 'x', 'role' => \$role]);"));
        $this->assertSame(0, $touches('User::factory()->role(Role::Merchant)->create();'));
        $this->assertSame(0, $touches('$district->bid?->name; $partnership->bid; $bid->id'));
    }

    private function relative(string $path): string
    {
        return str_replace(base_path().'/', '', $path);
    }
}
