<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * ADR 0047, step 0: "the first employer", "the first BID" and "the default
 * district" are how the app picks an organization today. With more than one,
 * each of these is a leak, so new code must take the organization from the
 * signed-in login (step 1) or the district (step 2) instead.
 *
 * Every use in app/, routes/ and resources/views/ must be either ALLOWED
 * (legitimately global, with the reason) or KNOWN (to be removed, with the
 * ADR step that removes it). A new one fails, and so does a listed one that
 * has gone (take it off the list, so the list only shrinks). Seeders and
 * tests aren't scanned: they build the demo world on purpose. The public
 * landing page reads aggregate totals only (BidImpactMetrics::totals) and
 * uses none of these.
 */
class SingleTenantShortcutsTest extends TestCase
{
    private const SCANNED = ['app', 'routes', 'resources/views'];

    /** "First row" shortcuts that pick one organization for everyone. */
    public const PATTERN = '/Employer::(?:(?:orderBy\(\'id\'\)|query\(\))->)?(?:first|firstOrFail)\('
        .'|Bid::(?:(?:orderBy\([^)]*\)|query\(\))->)?(?:first|firstOrFail|value)\('
        .'|District::(?:default|first|firstOrFail)\('
        .'|(?:Employee|Merchant)::(?:with\([^)]*\)->)?orderBy\(\'id\'\)->(?:first|firstOrFail)\(/';

    /** Legitimately global: "path:line" (or a folder ending in /) => why. */
    private const ALLOWED = [
        'app/Console/' => 'Console commands run as the platform, never for a signed-in organization.',
        'routes/console.php:45' => 'demo:seed-if-empty: adds the demo district\'s extras to the demo BID (console, demo world only).',
        'app/Services/Payments/StripeReconciliation.php:70' => 'Reconciliation is platform-wide by design (one Stripe balance); the first BID\'s date is only its "since".',
        'app/Services/Sandbox/SandboxTemplateBuilder.php:111' => 'Builds the sandbox template from the demo world (scheduler, never a web request).',
    ];

    /** To be removed: "path:line" => [ADR 0047 step, why]. */
    private const KNOWN = [
        'app/Http/Controllers/Employer/EmployerDashboardController.php:57' => [1, 'Every HR admin gets the first employer (all dashboard actions).'],
        'app/Http/Controllers/Employer/PayrollReportController.php:62' => [1, 'Payroll CSV of the first employer.'],
        'app/Http/Controllers/CorrectionRequestController.php:62' => [1, 'Unspent-credit refund request for the first employer.'],
        'app/Http/Controllers/BidAdmin/BidAdminController.php:21' => [2, 'Fraud Review header names the first BID.'],
        'app/Http/Controllers/BidAdmin/ImpactController.php:20' => [2, 'Impact page names the first BID.'],
        'app/Http/Controllers/BidAdmin/ParticipationController.php:49' => [2, 'Participation page names the first BID.'],
        'app/Http/Controllers/BidAdmin/MerchantEligibilityController.php:32' => [2, 'Eligibility queue names the first BID.'],
        'app/Http/Controllers/BidAdmin/PartnershipController.php:41' => [2, 'Partnership review: the default district.'],
        'app/Http/Controllers/BidAdmin/PartnershipController.php:57' => [2, 'Partnership change: the default district.'],
        'app/Http/Controllers/BidAdmin/PartnershipController.php:72' => [2, 'A new partnership goes to the first BID.'],
        'app/Http/Controllers/BidAdmin/PartnershipController.php:134' => [2, 'Partnership page: the default district.'],
        'app/Http/Controllers/BidAdmin/ProgramFeeController.php:33' => [2, 'Program fee page: the default district.'],
        'app/Http/Controllers/BidAdmin/ProgramFeeController.php:63' => [2, 'Program fee payment: the default district.'],
        'app/Http/Controllers/BidAdmin/ProgramFeeController.php:82' => [2, 'District program settings: the default district.'],
        'app/Http/Controllers/Employee/ResolvesEmployee.php:31' => [3, 'Judge fallback: the first employee; should be the is_demo world.'],
        'app/Http/Controllers/Merchant/ResolvesMerchant.php:14' => [3, 'Judge fallback: the first merchant; should be the is_demo world.'],
        'app/Http/Controllers/Merchant/MerchantDashboardController.php:38' => [3, 'Judge fallback: the first merchant; should be the is_demo world.'],
        'app/Services/DemoActivity/ActivityGenerator.php:89' => [3, 'Demo activity buys for the first employer; should be is_demo rows only.'],
        'app/Http/Controllers/Districts/DistrictMapController.php:27' => [4, 'Public district map: the default district (public information).'],
        'app/Http/Controllers/Districts/ApplyController.php:40' => [9, 'The merchant application form shows the default district.'],
        'app/Http/Controllers/SandboxApplyController.php:35' => [9, 'Sandbox application form: the default district.'],
        'app/Http/Controllers/SandboxApplyController.php:45' => [9, 'Sandbox application form: the default district.'],
        'app/Http/Controllers/SandboxApplyController.php:59' => [9, 'Sandbox application form: the default district.'],
        'app/Services/Districts/MerchantApplications.php:76' => [9, 'Every application goes to the default district.'],
        'app/Services/Districts/MerchantApplications.php:217' => [9, 'A new merchant gets the first BID.'],
        'app/Services/Districts/MerchantApplications.php:250' => [9, 'A new merchant gets the first BID.'],
    ];

    public function test_every_single_tenant_shortcut_is_allowed_or_known(): void
    {
        $found = $this->hits();
        $listed = [...array_keys(self::ALLOWED), ...array_keys(self::KNOWN)];

        $new = array_values(array_filter($found, fn (string $hit) => ! $this->isAllowed($hit) && ! array_key_exists($hit, self::KNOWN)));
        $gone = array_values(array_filter($listed, fn (string $entry) => ! str_ends_with($entry, '/') && ! in_array($entry, $found, true)));

        $this->assertSame([], $new, 'New "first row" shortcuts. Take the organization from the signed-in login or the district (ADR 0047); '
            .'if it is really global, add it to ALLOWED with the reason. If a line only moved, update its number.');
        $this->assertSame([], $gone, 'These listed shortcuts are gone (or moved): take them off the list or update the line number.');
    }

    public function test_the_lists_dont_overlap_and_say_why(): void
    {
        $this->assertSame([], array_values(array_intersect(array_keys(self::ALLOWED), array_keys(self::KNOWN))));

        foreach (self::KNOWN as $entry => [$step, $why]) {
            $this->assertContains($step, [1, 2, 3, 4, 9], $entry);
            $this->assertNotSame('', trim($why), $entry);
        }
        foreach (self::ALLOWED as $entry => $why) {
            $this->assertNotSame('', trim($why), $entry);
        }
    }

    public function test_the_pattern_finds_the_shortcuts_and_leaves_scoped_queries_alone(): void
    {
        foreach ([
            "Employer::orderBy('id')->first()", "Employer::orderBy('id')->firstOrFail()", 'Employer::first()', 'Employer::query()->first()',
            'Bid::first()', 'Bid::firstOrFail()', "Bid::orderBy('id')->value('created_at')", 'District::default()',
            "Employee::with('employer')->orderBy('id')->first()", "Merchant::orderBy('id')->first()",
        ] as $shortcut) {
            $this->assertMatchesRegularExpression(self::PATTERN, $shortcut);
        }

        foreach ([
            "Employer::where('district_id', \$d->id)->first()", "Employer::orderBy('id')->get()", 'District::find($id)',
            "Merchant::where('name', \$name)->first()", '$user->employee()->first()', 'Partnership::forDistrict($district)',
        ] as $scoped) {
            $this->assertDoesNotMatchRegularExpression(self::PATTERN, $scoped);
        }
    }

    /** @return list<string> "path:line" of every match */
    private function hits(): array
    {
        $root = dirname(__DIR__, 2);
        $hits = [];

        foreach (self::SCANNED as $dir) {
            foreach (Finder::create()->files()->name('*.php')->in("{$root}/{$dir}")->sortByName() as $file) {
                foreach (preg_split('/\R/', $file->getContents()) as $i => $line) {
                    if (preg_match(self::PATTERN, $line)) {
                        $hits[] = $dir.'/'.str_replace('\\', '/', $file->getRelativePathname()).':'.($i + 1);
                    }
                }
            }
        }

        return array_values(array_unique($hits));
    }

    private function isAllowed(string $hit): bool
    {
        foreach (array_keys(self::ALLOWED) as $entry) {
            if ($hit === $entry || (str_ends_with($entry, '/') && str_starts_with($hit, $entry))) {
                return true;
            }
        }

        return false;
    }
}
