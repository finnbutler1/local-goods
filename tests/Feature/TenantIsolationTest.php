<?php

namespace Tests\Feature;

use App\Enums\Role;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        '/bid-admin as A:bid_admin' => ['app/Http/Controllers/BidAdmin/BidAdminController.php:14', 2, "Fraud Review lists every district's payments."],
        '/bid-admin as B:bid_admin' => ['app/Http/Controllers/BidAdmin/BidAdminController.php:14', 2, "Fraud Review lists every district's payments."],
        '/bid-admin/applications as A:bid_admin' => ['app/Http/Controllers/BidAdmin/ApplicationController.php:31', 2, "The queue lists every district's applications."],
        '/bid-admin/applications as B:bid_admin' => ['app/Http/Controllers/BidAdmin/ApplicationController.php:31', 2, "The queue lists every district's applications."],
        '/bid-admin/applications/{application} as A:bid_admin' => ['app/Http/Controllers/BidAdmin/ApplicationController.php:41', 2, "{application} isn't checked against the BID admin's district."],
        '/bid-admin/applications/{application} as B:bid_admin' => ['app/Http/Controllers/BidAdmin/ApplicationController.php:41', 2, "{application} isn't checked against the BID admin's district."],
        '/bid-admin/corrections as A:bid_admin' => ['app/Http/Controllers/BidAdmin/CorrectionsController.php:37', 2, "The corrections queue lists every district's requests."],
        '/bid-admin/corrections as B:bid_admin' => ['app/Http/Controllers/BidAdmin/CorrectionsController.php:37', 2, "The corrections queue lists every district's requests."],
        '/bid-admin/impact as A:bid_admin' => ['app/Services/BidImpactMetrics.php:81', 2, "The per-employer table lists every employer, not the district's."],
        '/bid-admin/impact.csv as A:bid_admin' => ['app/Services/BidImpactMetrics.php:44', 2, 'Impact figures count every district (no district filter).'],
        '/bid-admin/impact.csv as B:bid_admin' => ['app/Services/BidImpactMetrics.php:44', 2, 'Impact figures count every district (no district filter).'],
        '/bid-admin/participation as A:bid_admin' => ['app/Http/Controllers/BidAdmin/ParticipationController.php:30', 2, 'The merchant roster and totals cover every district.'],
        '/bid-admin/participation as B:bid_admin' => ['app/Http/Controllers/BidAdmin/ParticipationController.php:30', 2, 'The merchant roster and totals cover every district.'],
        '/bid-admin/partnership as B:bid_admin' => ['app/Http/Controllers/BidAdmin/PartnershipController.php:41', 2, "Every BID admin sees the default district's partnership."],
        '/bid-admin/program-fee as B:bid_admin' => ['app/Http/Controllers/BidAdmin/ProgramFeeController.php:33', 2, "Every BID admin sees the default district's program fee."],
        '/employer as B:employer_admin' => ['app/Http/Controllers/Employer/EmployerDashboardController.php:57', 1, "Every HR admin gets the first employer's dashboard."],
        '/employer/payroll.csv as B:employer_admin' => ['app/Http/Controllers/Employer/PayrollReportController.php:62', 1, "Every HR admin gets the first employer's payroll."],
        '/employer/purchases/{purchase}/status as B:employer_admin' => ['app/Http/Controllers/Employer/EmployerDashboardController.php:57', 1, "The purchase is compared with the first employer, not the HR admin's."],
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
        ];

        foreach ($own as [$tenant, $role, $uri, $text]) {
            $body = $this->body($this->actingAs($this->tenantUser($tenant, $role))->get($uri));
            $this->assertStringContainsString($text, $body, "{$uri} as {$tenant}:{$role->value} should show its own row.");
        }
    }

    public function test_the_known_leaks_name_real_files_and_steps(): void
    {
        foreach (self::KNOWN_READ_LEAKS as $key => [$at, $step, $why]) {
            $this->assertFileExists(base_path(explode(':', $at)[0]), "{$key}: {$at}");
            $this->assertContains($step, [1, 2, 3, 4, 9], "{$key}: step");
            $this->assertNotSame('', trim($why), "{$key}: reason");
        }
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
