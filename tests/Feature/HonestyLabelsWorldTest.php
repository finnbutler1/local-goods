<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\District;
use App\Services\BidImpactMetrics;
use App\Services\Reports\Measures;
use App\Support\HonestyLabels;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SweepsPages;
use Tests\Concerns\TwoTenants;
use Tests\TestCase;

/**
 * The honesty labels follow the world (ADR 0047 step 8). Tenant B is a
 * real organization: none of its signed-in pages (the app shell and the
 * sign-in shell) may say anything is fictional, and its print header says
 * "Prototype" with the money mode. Tenant A (the demo) and the signed-out
 * public pages keep the demo wording. The platform admin gets the real
 * wording once any real district exists.
 */
class HonestyLabelsWorldTest extends TestCase
{
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use SweepsPages;
    use TwoTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();
    }

    /** Claims that every person or business here is fictional: never on a real organization's signed-in pages. */
    private const BLANKET_CLAIMS = [
        'All people and transactions are fictional', 'All businesses, people and transactions are fictional',
        'All businesses, people, and transactions are fictional', 'Demo: fictional data', 'Demo data:', 'All are fictional',
        'in it is fictional', 'Demo account', 'Fictional demo businesses', 'Demo merchant (fictional)', 'in this demo are fictional',
    ];

    /**
     * Policy pages that also describe the public demo, in sentences scoped to it ("the public demo's
     * people are fictional", "a private fictional copy of the demo"). They may say "fictional"; never
     * a blanket claim.
     */
    private const DEMO_SCOPED_PAGES = ['/privacy', '/terms', '/faq', '/security'];

    /** The signed-in shells: the app shell, and the sign-in shell (choose, invite, two-step pages). */
    private function signedInShell(string $html): bool
    {
        return str_contains($html, '<body class="min-h-screen bg-page') || str_contains($html, 'mx-auto w-full max-w-md px-4 pb-8');
    }

    public function test_no_signed_in_page_of_a_real_organization_says_fictional(): void
    {
        $checked = 0;
        $found = [];
        foreach (self::TENANT_ROLES as $role) {
            $user = $this->tenantUser('B', $role);
            foreach ($this->pages() as $uri) {
                $response = $this->actingAs($user)->get($uri);
                $html = (string) $response->getContent();
                if (! $response->isOk() || ! $this->signedInShell($html)) {
                    continue;
                }
                $checked++;
                foreach (self::BLANKET_CLAIMS as $claim) {
                    if (str_contains($html, $claim)) {
                        $found[] = "{$uri} as B:{$role->value}: \"{$claim}\"";
                    }
                }
                if (! in_array($uri, self::DEMO_SCOPED_PAGES, true) && stripos($html, 'fictional') !== false) {
                    $found[] = "{$uri} as B:{$role->value}: \"fictional\"";
                }
                if (str_contains($html, 'data-print-header')) {
                    $this->assertStringContainsString(HonestyLabels::REAL_TITLE.' · ', $html, "{$uri} as B:{$role->value}: print header");
                    $this->assertStringContainsString('no real money', $html);
                }
            }
        }

        $this->assertSame([], $found, 'A real organization\'s signed-in page says something is fictional');
        $this->assertGreaterThan(30, $checked, 'The sweep reached the signed-in pages');
    }

    public function test_the_real_wording_names_the_prototype_and_the_money_mode(): void
    {
        $wallet = $this->actingAs($this->tenantUser('B', Role::Employee))->get('/employee')->assertOk();
        $wallet->assertSee('Prototype. Payments are simulated: no real money is charged or paid out.')
            ->assertSee('data-honesty-real', false)
            ->assertSee('Prototype · Simulated payments, no real money');
    }

    public function test_the_demo_world_keeps_the_demo_wording(): void
    {
        foreach (self::TENANT_ROLES as $role) {
            $this->actingAs($this->tenantUser('A', $role))->get(route($role->dashboardRoute()))->assertOk()
                ->assertSee('All businesses, people and transactions are fictional.')
                ->assertSee('Demo: fictional data · Simulated payments, no real money')
                ->assertDontSee('data-honesty-real', false);
        }
        $this->actingAs($this->tenantUser('A', Role::Employee))->get('/employee')->assertOk()->assertSee('Demo account');
        $this->actingAs($this->tenantUser('A', Role::BidAdmin))->get('/bid-admin/impact')->assertOk()->assertSee('Demo data: all people and transactions are fictional.');
    }

    public function test_signed_out_pages_keep_describing_the_demo(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('Demo data: all people and transactions are fictional.')
            ->assertSee('All businesses, people, and transactions are fictional.')
            ->assertSee('Demo: fictional data');
        $this->get('/login')->assertOk()->assertSee('All businesses, people and transactions are fictional.')->assertSee('Demo: fictional data');
    }

    public function test_the_landing_totals_count_the_demo_world_only(): void
    {
        $landing = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString(self::MARKER_B, $landing);
        $totals = app(BidImpactMetrics::class)->totals(Measures::demoWorld());
        $all = app(BidImpactMetrics::class)->totals();
        $this->assertSame($all['visits'] - 1, $totals['visits'], 'Tenant B\'s one cleared sale is left out');
        $this->assertSame($all['employers'] - 1, $totals['employers']);
    }

    public function test_the_platform_admin_gets_the_real_wording_once_a_real_district_exists(): void
    {
        $admin = $this->signIn(Role::PlatformAdmin);
        $this->actingAs($admin)->get('/admin')->assertOk()->assertSee('data-honesty-real', false)->assertDontSee('All people and transactions are fictional.');

        District::where('is_demo', false)->each(fn ($d) => $d->forceFill(['is_demo' => true])->saveQuietly());
        $this->assertTrue(HonestyLabels::demoFor($admin->fresh()));
    }

    public function test_one_district_pages_follow_that_district(): void
    {
        $this->actingAs($this->tenantUser('B', Role::BidAdmin))->get('/bid-admin/impact')->assertOk()->assertDontSee('fictional')->assertSee('data-honesty-real', false);
        $this->actingAs($this->tenantUser('B', Role::BidAdmin))->get('/where-the-money-is')->assertOk()->assertDontSee('fictional');
        $this->actingAs($this->tenantUser('B', Role::BidAdmin))->get('/bid-admin/participation')->assertOk()->assertSee('Approved and live in the district')->assertDontSee('Fictional demo businesses');
    }

    public function test_the_flag_is_on_so_real_districts_can_be_added_on_live(): void
    {
        $this->assertTrue(HonestyLabels::followTheWorld());
    }
}
