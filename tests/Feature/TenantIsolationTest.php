<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SweepsPages;
use Tests\Concerns\TwoTenants;
use Tests\TestCase;

/**
 * ADR 0047, step 0: no page, CSV or JSON answer shows one organization's
 * data to another. Every parameterless GET route (so a page added later is
 * covered) plus the parameterized GETs that take a tenant's row, opened
 * signed out and as each tenant's HR admin, employee, merchant and BID
 * admin, looking for the other tenant's marker.
 *
 * Both directions are swept. Tenant A is the seeded world and has the lowest
 * ids, so a page that takes "the first employer" looks right to A's HR admin
 * and wrong only to B's: that is today's biggest leak.
 *
 * Not swept, on purpose:
 * - the platform admin, who is global by design (ADR 0047 §2.5: one Stripe
 *   balance, solvency and reconciliation stay platform-wide);
 * - judges, who only ever "view as" the demo world, read-only, and whose
 *   links ended with judging (2026-11-30).
 *
 * Step 1 took the HR admin's employer from their membership: the employer
 * pages, payroll CSV and purchase status no longer leak. Step 2 took the
 * BID admin's district from their membership: every BID page and the
 * impact CSV show only that district. What they leave open on purpose is in
 * KNOWN_MEMBERSHIP_GAPS and KNOWN_DISTRICT_GAPS.
 *
 * Today's leaks are listed in KNOWN_READ_LEAKS with the ADR step that
 * removes them. The test fails on a leak that isn't listed, and on a listed
 * leak that no longer happens (take it off the list), so the list only
 * shrinks.
 */
class TenantIsolationTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate, SweepsPages, TwoTenants;

    /**
     * "<uri> as <tenant>:<role>" or "<uri> signed out" => [where the leak
     * comes from (file:line), the ADR 0047 step that fixes it, why].
     *
     * @var array<string, array{0: string, 1: int, 2: string}>
     */
    private const KNOWN_READ_LEAKS = [
    ];

    /**
     * What steps 1 and 2 leave open on purpose (Finn, 2026-12-10): only the
     * employer and BID pages need a membership yet. Each is checked for real; once a
     * later step closes it, the test fails until it is taken off the list.
     * "<what>" => [ADR 0047 step, why].
     *
     * @var array<string, array{0: int, 1: string}>
     */
    private const KNOWN_MEMBERSHIP_GAPS = [
        '/employee opens for an employee with no membership' => [5, 'Every role page requires an active membership from step 5.'],
        '/merchant opens for a merchant with no membership' => [5, 'Every role page requires an active membership from step 5.'],
        '/admin opens for a platform admin with no membership' => [5, 'Every role page requires an active membership from step 5.'],
        'memberships:purge does not exist' => [5, 'memberships:purge (--dry-run, DAILY_PURGES, tests) ships with revocation in step 5.'],
        'the predeploy hook still runs memberships:top-up' => [6, 'Remove memberships:top-up from the predeploy hook once invites create memberships; after that, memberships come only from invites or an admin. memberships:audit stays.'],
    ];

    /**
     * What step 2 leaves open on purpose (Finn, 2026-12-10). Each is checked
     * for real: once the step that closes it lands, the test fails until it
     * is taken off the list. "<what>" => [ADR 0047 step, why].
     *
     * @var array<string, array{0: int, 1: string}>
     */
    private const KNOWN_DISTRICT_GAPS = [
        'landing page and public copy say "employers in the Golden Triangle"' => [7, 'Make it district-neutral once a second real district can be added (the platform admin adds a district in step 7).'],
        'platform admin district picker on one-district pages' => [7, 'The platform admin sees the demo district on partnership, program fee, impact, participation and eligibility ("Viewing: …"); a picker comes when the platform admin adds a district.'],
        'honesty labels must follow the world (demo vs real) before a real organization exists' => [8, 'Every page says "Demo: fictional data" and "All people and transactions are fictional", which is true while only the demo world exists (step 3 marks tenant B real for the tests). Before employer sign-up lets a real organization in, the labels must say so only in the demo world.'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();
    }

    public function test_no_page_shows_the_other_tenant_beyond_the_known_leaks(): void
    {
        $found = $this->readLeaks();

        $new = array_diff_key($found, self::KNOWN_READ_LEAKS);
        $fixed = array_diff_key(self::KNOWN_READ_LEAKS, $found);

        $this->assertSame([], $new, "New cross-tenant leaks (fix them, or list them in KNOWN_READ_LEAKS with the ADR step that fixes them):\n"
            .$this->describe($new));
        $this->assertSame([], array_keys($fixed), 'These known leaks no longer happen: take them off KNOWN_READ_LEAKS.');
    }

    /** The sweep would pass on blank pages, so each tenant must see its own marked rows. */
    public function test_each_tenant_sees_its_own_rows(): void
    {
        $own = [
            ['B', Role::Employee, '/employee', 'ZZTENANTB Cafe'],
            ['B', Role::Merchant, '/merchant', 'ZZTENANTB Cafe'],
            ['A', Role::EmployerAdmin, '/employer', 'ZZTENANTAPUR1'],
            ['A', Role::BidAdmin, '/bid-admin/applications', 'ZZTENANTA Bakery'],
            ['B', Role::BidAdmin, '/bid-admin', 'ZZTENANTB Cafe'],
            ['B', Role::BidAdmin, '/bid-admin/applications', 'ZZTENANTB Bakery'],
            ['B', Role::BidAdmin, '/bid-admin/participation', 'ZZTENANTB Cafe'],
            ['B', Role::BidAdmin, '/bid-admin/impact', 'ZZTENANTB Employer'],
            ['B', Role::BidAdmin, '/bid-admin/partnership', 'ZZTENANTB data terms'],
        ];

        foreach ($own as [$tenant, $role, $uri, $text]) {
            $body = $this->body($this->actingAs($this->tenantUser($tenant, $role))->get($uri));
            $this->assertStringContainsString($text, $body, "{$uri} as {$tenant}:{$role->value} should show its own row.");
        }
    }

    public function test_the_membership_gaps_are_still_open_and_nothing_else(): void
    {
        $open = $this->openMembershipGaps();

        $this->assertSame([], array_values(array_diff($open, array_keys(self::KNOWN_MEMBERSHIP_GAPS))), 'Unlisted gap');
        $this->assertSame([], array_values(array_diff(array_keys(self::KNOWN_MEMBERSHIP_GAPS), $open)),
            'These membership gaps are closed now: take them off KNOWN_MEMBERSHIP_GAPS.');

        // Closed in step 1: an HR admin with no membership sees the plain page, not an employer.
        // Closed in step 2: a BID admin with no district membership, on every BID page.
        $closed = [
            [User::factory()->role(Role::EmployerAdmin)->create(), '/employer'],
            [User::factory()->role(Role::BidAdmin)->create(), '/bid-admin/home'],
            [User::factory()->role(Role::BidAdmin)->create(), '/bid-admin'],
            [User::factory()->role(Role::BidAdmin)->create(), '/bid-admin/impact.csv'],
        ];
        foreach ($closed as [$user, $uri]) {
            $this->actingAs($user)->get($uri)->assertForbidden()->assertSee("You're not linked to an organization yet", false)
                ->assertDontSee(self::MARKER_A)->assertDontSee(self::MARKER_B);
        }

        foreach (self::KNOWN_MEMBERSHIP_GAPS as $gap => [$step, $why]) {
            $this->assertContains($step, [5, 6], $gap);
            $this->assertNotSame('', trim($why), $gap);
        }
    }

    /** @return list<string> the KNOWN_MEMBERSHIP_GAPS keys that are open today */
    private function openMembershipGaps(): array
    {
        $employer = $this->tenants['B']['employer'];
        $district = $this->tenants['B']['district'];
        $bare = fn (Role $role) => User::factory()->role($role)->create(['name' => 'No Membership '.$role->value]);

        $employee = $bare(Role::Employee);
        Employee::create(['employer_id' => $employer->id, 'display_name' => 'No Membership Employee', 'user_id' => $employee->id]);
        $merchant = $bare(Role::Merchant);
        Merchant::create(['bid_id' => $this->tenants['B']['bid']->id, 'name' => 'No Membership Shop', 'category' => 'retail',
            'address' => '60 Massachusetts Ave NE', 'user_id' => $merchant->id, 'district_id' => $district->id,
            'latitude' => 38.8977, 'longitude' => -77.0062, 'district_approved_at' => now(), 'live_at' => now()]);

        $pages = [
            '/employee opens for an employee with no membership' => [$employee, '/employee'],
            '/merchant opens for a merchant with no membership' => [$merchant, '/merchant'],
            '/admin opens for a platform admin with no membership' => [$bare(Role::PlatformAdmin), '/admin'],
        ];

        $open = [];
        foreach ($pages as $gap => [$user, $uri]) {
            $this->assertSame(0, $user->memberships()->count());
            $response = $this->actingAs($user)->get($uri);
            if ($response->isOk()) {
                $open[] = $gap;
            } else {
                $response->assertForbidden()->assertSee("You're not linked to an organization yet", false);
            }
        }

        if (! array_key_exists('memberships:purge', Artisan::all())) {
            $open[] = 'memberships:purge does not exist';
        }

        if (str_contains((string) file_get_contents(base_path('.platform/hooks/predeploy/01_database.sh')), 'memberships:top-up')) {
            $open[] = 'the predeploy hook still runs memberships:top-up';
        }

        return $open;
    }

    public function test_the_district_gaps_are_still_open_and_nothing_else(): void
    {
        $this->assertSame(array_keys(self::KNOWN_DISTRICT_GAPS), $this->openDistrictGaps(),
            'A district gap closed: take it off KNOWN_DISTRICT_GAPS (or a new one opened).');

        foreach (self::KNOWN_DISTRICT_GAPS as $gap => [$step, $why]) {
            $this->assertContains($step, [7, 8], $gap);
            $this->assertNotSame('', trim($why), $gap);
        }
    }

    /** @return list<string> the KNOWN_DISTRICT_GAPS keys that are open today, in list order */
    private function openDistrictGaps(): array
    {
        $open = [];

        // Signed out: the landing page's sign line names the pilot district.
        if (str_contains($this->body($this->get('/')->assertOk()), 'employers in the Golden Triangle')) {
            $open[] = 'landing page and public copy say "employers in the Golden Triangle"';
        }

        // No picker: asking for district B still shows the demo district's partnership.
        $platform = $this->signIn(Role::PlatformAdmin);
        $page = $this->body($this->actingAs($platform)->get('/bid-admin/partnership?district='.$this->tenants['B']['district']->slug)->assertOk());
        if (str_contains($page, self::MARKER_A.' terms') && ! str_contains($page, self::MARKER_B) && str_contains($page, 'data-viewing-district')) {
            $open[] = 'platform admin district picker on one-district pages';
        }

        // Closed in step 4: BID admin B sees its district's view, never tenant A's rows and no
        // Operating row in any form (WhereTheMoneyIsDistrictTest has the figures).
        $money = $this->body($this->actingAs($this->tenantUser('B', Role::BidAdmin))->get('/where-the-money-is')->assertOk());
        $this->assertSame([], $this->markedStrings(TestResponse::fromBaseResponse(response($money)), self::markerPatterns('A')));
        $this->assertStringNotContainsString('data-operating-funds', $money);
        $this->assertStringContainsString('data-district-view', $money);

        // Tenant B is a real organization (is_demo false, ADR 0047 step 3), yet its pages say the data is fictional.
        $this->assertFalse($this->tenants['B']['district']->fresh()->is_demo, 'Tenant B is the real world');
        $wallet = $this->body($this->actingAs($this->tenantUser('B', Role::Employee))->get('/employee')->assertOk());
        if (str_contains($wallet, 'All people and transactions are fictional.') || str_contains($wallet, 'Demo: fictional data')) {
            $open[] = 'honesty labels must follow the world (demo vs real) before a real organization exists';
        }

        return $open;
    }

    /**
     * Closed in step 4: the signed-in pages of another district's organizations take the
     * district's name from the data. Only the signed-in app pages (x-app-shell); the
     * public pages keep the pilot's marketing copy and the "Not affiliated" footer.
     */
    private const KEPT_GOLDEN_TRIANGLE_PAGES = [
        '/business-model' => 'The projection is modelled on the Golden Triangle pilot (marketing, kept on purpose).',
        '/projection' => 'The public projection describes the Golden Triangle pilot (marketing, kept on purpose).',
        '/eval/merchants' => 'Finn labelled 60 real Golden Triangle businesses: a fact about the eval.',
        '/who-does-what' => 'The disclaimer that the demo Golden Triangle partnership is not an actual agreement.',
    ];

    public function test_no_signed_in_page_of_another_district_says_golden_triangle(): void
    {
        $checked = 0;
        foreach (self::TENANT_ROLES as $role) {
            $user = $this->tenantUser('B', $role);
            foreach ($this->pages() as $uri) {
                if (array_key_exists($uri, self::KEPT_GOLDEN_TRIANGLE_PAGES)) {
                    continue;
                }
                $response = $this->actingAs($user)->get($uri);
                $html = $this->body($response);
                if (! $response->isOk() || ! str_contains($html, '<body class="min-h-screen bg-page')) {
                    continue;
                }
                $checked++;
                if (str_contains($html, 'Golden Triangle')) {
                    $found[] = "{$uri} as B:{$role->value}";
                }
            }
        }
        $this->assertSame([], $found ?? [], 'Hard-coded "Golden Triangle" on another district\'s signed-in pages');
        $this->assertGreaterThan(20, $checked, 'The sweep reached the signed-in pages');

        // The header line says tenant B's own district.
        $this->assertStringContainsString(self::MARKER_B.' BID BID · '.self::MARKER_B.' City',
            $this->body($this->actingAs($this->tenantUser('B', Role::BidAdmin))->get('/bid-admin/home')->assertOk()));
    }

    public function test_the_known_leaks_name_real_files_and_steps(): void
    {
        foreach (self::KNOWN_READ_LEAKS as $key => [$at, $step, $why]) {
            $this->assertFileExists(base_path(explode(':', $at)[0]), "{$key}: {$at}");
            $this->assertContains($step, [1, 2, 3, 4, 9], "{$key}: step");
            $this->assertNotSame('', trim($why), "{$key}: reason");
        }

        // Steps 1 to 3 fixed every read leak step 0 found; none is fixed by steps 1 to 3 any more.
        $this->assertSame([], array_keys(array_filter(self::KNOWN_READ_LEAKS, fn ($leak) => in_array($leak[1], [1, 2, 3], true))),
            'A step-1, 2 or 3 read leak is listed again');
    }

    /** @return array<string, list<string>> leak key => the other tenant's marked strings seen */
    private function readLeaks(): array
    {
        $found = [];

        // Signed out: neither tenant's private rows. What a public page opens to everyone
        // (merchant names and addresses, district names) is public business information.
        $public = [];
        foreach ($this->urisFor(null) as $label => $uri) {
            $response = $this->get($uri);
            if ($response->isOk()) {
                $public[] = $label;
            }
            $seen = $this->markedStrings($response, [...self::privatePatterns('A'), ...self::privatePatterns('B')]);
            if ($seen !== []) {
                $found["{$label} signed out"] = $seen;
            }
        }

        foreach (['A', 'B'] as $tenant) {
            $other = self::otherTenant($tenant);

            foreach (self::TENANT_ROLES as $role) {
                $user = $this->tenantUser($tenant, $role);

                foreach ($this->urisFor($other) as $label => $uri) {
                    $patterns = in_array($label, $public, true) ? self::privatePatterns($other) : self::markerPatterns($other);
                    $response = $this->actingAs($user)->get($uri);
                    $seen = $this->markedStrings($response, $patterns);
                    // Another tenant's row by id should be a 404, even when the answer shows no marker.
                    if ($seen === [] && str_contains($label, '{') && $response->isOk()) {
                        $seen = ['200 for the other tenant\'s row (should be 404)'];
                    }
                    if ($seen !== []) {
                        $found["{$label} as {$tenant}:{$role->value}"] = $seen;
                    }
                }
            }
        }

        ksort($found);

        return $found + $this->aggregateLeaks();
    }

    /**
     * The tenant's patterns without its public business information: a
     * merchant's name and address and a district's name, which public pages
     * (the district map) show to everyone.
     *
     * @return list<string>
     */
    private static function privatePatterns(string $tenant): array
    {
        $patterns = self::markerPatterns($tenant);
        $patterns[0] = str_replace('[A-Za-z0-9 .]', '(?! Shop| Cafe| St NW| District)[A-Za-z0-9 .]', $patterns[0]);

        return $patterns;
    }

    /**
     * Every parameterless GET route (pages, CSVs, JSON such as the sale
     * pop-up) plus the GET routes that take one of $other's rows, keyed by
     * a label without ids (ids differ between SQLite and MySQL runs).
     *
     * @return array<string, string> label => uri
     */
    private function urisFor(?string $other): array
    {
        $uris = array_combine($this->pages(), $this->pages());

        if ($other !== null) {
            $ids = $this->tenantIds($other);
            $uris['/bid-admin/applications/{application}'] = "/bid-admin/applications/{$ids['application']}";
            $uris['/employer/purchases/{purchase}/status'] = "/employer/purchases/{$ids['purchase']}/status";
            $uris['/employee/pay-code/{payCode}/status'] = "/employee/pay-code/{$ids['payCode']}/status";
        }

        return $uris;
    }

    /**
     * The marked strings in a 200 answer of any kind (HTML, CSV, JSON).
     *
     * @param  list<string>  $patterns
     * @return list<string>
     */
    private function markedStrings(TestResponse $response, array $patterns): array
    {
        if (! $response->isOk()) {
            return [];
        }

        $body = $this->body($response);
        $seen = [];
        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $body, $m);
            $seen = [...$seen, ...array_map('trim', $m[0])];
        }

        return array_values(array_unique($seen));
    }

    /**
     * Figures with no names can't carry a marker, so the impact CSV (the
     * same numbers as the impact page) is checked by count: each tenant's
     * BID admin should count only the one employer in its district.
     *
     * @return array<string, list<string>>
     */
    private function aggregateLeaks(): array
    {
        $found = [];

        foreach (['A', 'B'] as $tenant) {
            $response = $this->actingAs($this->tenantUser($tenant, Role::BidAdmin))->get('/bid-admin/impact.csv');
            $response->assertOk();
            $rows = array_map('str_getcsv', array_filter(explode("\n", $this->body($response))));
            $column = array_search('Employers participating', $rows[0], true);
            $sinceLaunch = collect($rows)->first(fn ($row) => $row[0] === 'Since launch');

            if ((int) $sinceLaunch[$column] !== 1) {
                $found["/bid-admin/impact.csv as {$tenant}:bid_admin"] = ["Employers participating: {$sinceLaunch[$column]} (its own district has 1)"];
            }
        }

        return $found;
    }

    private function body(TestResponse $response): string
    {
        $content = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();

        return str_replace('<wbr>', '', $content);
    }

    /** @param  array<string, list<string>|array>  $leaks */
    private function describe(array $leaks): string
    {
        return collect($leaks)->map(fn ($seen, $key) => "- {$key}: ".implode(' | ', array_slice($seen, 0, 4)))->implode("\n");
    }
}
