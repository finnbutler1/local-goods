<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\MerchantApplication;
use App\Models\Redemption;
use App\Models\RedemptionDecision;
use App\Models\User;
use App\Services\RedemptionReviewService;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\TwoTenants;
use Tests\TestCase;

/**
 * ADR 0047 step 2: every BID page and action is scoped to the BID admin's
 * own district, taken from their district membership. Tenant A is the
 * seeded Golden Triangle world, tenant B a second district with its own BID
 * (TwoTenants). Another district's payment or application answers 404 and
 * nothing changes; judges keep their read-only view of the demo district;
 * the platform admin still sees every district on the lists.
 */
class BidTenantIsolationTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SeedsOnAFixedDate, TwoTenants;

    /** Every BID admin page (and the CSV) a BID admin opens. */
    private const PAGES = [
        '/bid-admin/home', '/bid-admin', '/bid-admin/applications', '/bid-admin/corrections', '/bid-admin/participation',
        '/bid-admin/impact', '/bid-admin/impact.csv', '/bid-admin/partnership', '/bid-admin/program-fee', '/bid-admin/merchants',
        '/bid-admin/demo-activity', '/bid-admin/eval', '/where-the-money-is',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();
    }

    public function test_bid_admin_b_sees_only_district_b_on_every_bid_page(): void
    {
        $b = $this->tenantUser('B', Role::BidAdmin);

        foreach (self::PAGES as $uri) {
            $body = $this->body($this->actingAs($b)->get($uri)->assertOk());
            $this->assertDoesNotMatchRegularExpression('/'.self::MARKER_A.'/i', $body, "{$uri} shows tenant A");
            // "Golden Triangle" wording in headers is a known step-4 gap (TenantIsolationTest::KNOWN_DISTRICT_GAPS), not data.
            // The collusion example's help text names its demo merchant: that example is a known step-3 leak
            // (TenantWriteIsolationTest::KNOWN_WRITE_LEAKS), so its paragraph is left out here.
            $body = preg_replace('/<p id="example-help".*?<\/p>/s', '', $body);
            // The fraud eval report is fixed synthetic eval data, the same for everyone: it isn't a district's.
            foreach ($uri === '/bid-admin/eval' ? [] : ['Meridian Policy Group', 'Farragut Grind'] as $name) {
                $this->assertStringNotContainsString($name, $body, "{$uri} names {$name}");
            }
            $this->assertStringNotContainsString('data-viewing-district', $body, "{$uri}: a BID admin needs no \"Viewing\" line");
        }

        $this->actingAs($b)->get('/bid-admin')->assertSee('ZZTENANTB BID')->assertSee('ZZTENANTB Cafe');
        $this->actingAs($b)->get('/bid-admin/merchants')->assertSee('No candidate list for this district yet.');
        $this->actingAs($b)->get('/bid-admin/demo-activity')->assertSee('Demo activity runs in the demo district only.');
    }

    public function test_the_impact_csv_is_named_after_the_district_and_counts_it_alone(): void
    {
        $date = now()->setTimezone(config('fraud.timezone'))->format('Y-m-d');

        foreach (['A' => 'golden-triangle', 'B' => strtolower(self::MARKER_B)] as $tenant => $slug) {
            $response = $this->actingAs($this->tenantUser($tenant, Role::BidAdmin))->get('/bid-admin/impact.csv')
                ->assertOk()->assertDownload("{$slug}-impact-{$date}.csv");
            $rows = array_map('str_getcsv', array_filter(explode("\n", $this->body($response))));
            $since = collect($rows)->first(fn ($row) => $row[0] === 'Since launch');
            $this->assertContains('Employers whose staff spent', $rows[0]);
            $this->assertSame('1', $since[array_search('Employers whose staff spent', $rows[0], true)], "{$tenant}: its one employer");
        }
    }

    public function test_another_districts_held_payment_is_404_and_nothing_changes(): void
    {
        foreach (['A' => 'B', 'B' => 'A'] as $tenant => $other) {
            $admin = $this->tenantUser($tenant, Role::BidAdmin);
            $held = Redemption::findOrFail($this->tenantIds($other)['redemption']);
            $this->assertTrue($held->isUnderReview());

            $this->actingAs($admin)->post(route('bid-admin.approve', $held), ['reason' => 'Synthetic approve attempt.'])->assertNotFound();
            $this->actingAs($admin)->post(route('bid-admin.deny', $held), ['reason' => 'Synthetic deny attempt.', 'denial' => 'no_purchase',
                'confirmed' => Confirmations::DENY_HELD_PAYMENT])->assertNotFound();

            $this->assertTrue($held->fresh()->isUnderReview(), "{$tenant} changed {$other}'s payment");
            $this->assertSame(0, RedemptionDecision::where('redemption_id', $held->id)->count());
            $this->assertFalse(RedemptionDecision::mayCancel($admin, $held->forceFill(['channel' => Redemption::CHANNEL_IN_PERSON])));
        }

        // Its own district's held payment: the BID admin may decide.
        $own = Redemption::findOrFail($this->tenantIds('B')['redemption']);
        $this->actingAs($this->tenantUser('B', Role::BidAdmin))->post(route('bid-admin.approve', $own), ['reason' => 'Synthetic approval.'])->assertRedirect();
        $this->assertSame(Redemption::STATUS_APPROVED, $own->fresh()->status);
    }

    public function test_a_bid_admin_cannot_cancel_another_districts_in_person_payment(): void
    {
        $held = Redemption::findOrFail($this->tenantIds('A')['redemption']);
        DB::table('redemptions')->where('id', $held->id)->update(['channel' => Redemption::CHANNEL_IN_PERSON]);
        $held->refresh();

        $this->assertFalse(RedemptionDecision::mayCancel($this->tenantUser('B', Role::BidAdmin), $held));
        $this->assertTrue(RedemptionDecision::mayCancel($this->tenantUser('A', Role::BidAdmin), $held));

        try {
            app(RedemptionReviewService::class)->cancel($held, $this->tenantUser('B', Role::BidAdmin));
            $this->fail('A BID admin of another district cancelled the payment.');
        } catch (LogicException) {
            // refused
        }
        $this->assertTrue($held->fresh()->isUnderReview());
    }

    public function test_another_districts_application_is_404_and_nothing_changes(): void
    {
        foreach (['A' => 'B', 'B' => 'A'] as $tenant => $other) {
            $admin = $this->tenantUser($tenant, Role::BidAdmin);
            $application = MerchantApplication::findOrFail($this->tenantIds($other)['application']);
            $before = $application->only(['status', 'updated_at']);
            $events = $application->events()->count();

            $this->actingAs($admin)->get(route('bid-admin.applications.show', $application))->assertNotFound();
            $this->actingAs($admin)->post(route('bid-admin.applications.check', $application))->assertNotFound();
            $this->actingAs($admin)->post(route('bid-admin.applications.approve', $application), ['reason' => 'Synthetic approval.'])->assertNotFound();
            $this->actingAs($admin)->post(route('bid-admin.applications.decline', $application), ['reason' => 'Synthetic decline.',
                'confirmed' => Confirmations::DECLINE_APPLICATION])->assertNotFound();

            $this->assertEquals($before, $application->fresh()->only(['status', 'updated_at']));
            $this->assertSame($events, $application->events()->count());
            $this->actingAs($admin)->get('/bid-admin/applications')->assertDontSee($application->business_name);
        }
    }

    public function test_a_bid_admin_with_no_membership_gets_the_plain_page(): void
    {
        $bare = User::factory()->role(Role::BidAdmin)->withoutMembership()->create();

        foreach (self::PAGES as $uri) {
            $this->actingAsWithoutMembership($bare)->get($uri)->assertForbidden()->assertSee("You're not linked to an organization yet", false)
                ->assertDontSee(self::MARKER_A)->assertDontSee(self::MARKER_B);
        }
    }

    public function test_judges_still_view_the_demo_district_read_only(): void
    {
        $judge = User::factory()->role(Role::Judge)->create();

        foreach (array_diff(self::PAGES, ['/where-the-money-is']) as $uri) {
            $body = $this->body($this->actingAs($judge)->get($uri)->assertOk());
            $this->assertStringNotContainsString(self::MARKER_B, $body, "{$uri} shows tenant B to a judge");
        }
        $this->actingAs($judge)->get('/bid-admin')->assertSee('Golden Triangle BID');
        $this->actingAs($judge)->get(route('bid-admin.applications.show', $this->tenantIds('A')['application']))->assertOk();
        $this->actingAs($judge)->get(route('bid-admin.applications.show', $this->tenantIds('B')['application']))->assertNotFound();

        $held = Redemption::findOrFail($this->tenantIds('A')['redemption']);
        $this->actingAs($judge)->post(route('bid-admin.approve', $held), ['reason' => 'Synthetic judge attempt.'])->assertForbidden();
        $this->assertTrue($held->fresh()->isUnderReview());
    }

    public function test_the_platform_admin_still_sees_every_district(): void
    {
        $admin = $this->signIn(Role::PlatformAdmin);

        $this->actingAs($admin)->get('/bid-admin')->assertOk()->assertSee(self::MARKER_A.' Shop')->assertSee(self::MARKER_B.' Cafe');
        $this->actingAs($admin)->get('/bid-admin/applications')->assertOk()->assertSee(self::MARKER_A.' Bakery')->assertSee(self::MARKER_B.' Bakery');
        $this->actingAs($admin)->get(route('bid-admin.applications.show', $this->tenantIds('B')['application']))->assertOk();

        foreach (['/bid-admin/partnership', '/bid-admin/program-fee', '/bid-admin/impact', '/bid-admin/participation', '/bid-admin/merchants'] as $uri) {
            $this->actingAs($admin)->get($uri)->assertOk()->assertSee('Viewing: Golden Triangle (demo)');
        }
        $this->actingAs($admin)->get('/bid-admin')->assertDontSee('data-viewing-district', false);

        $held = Redemption::findOrFail($this->tenantIds('B')['redemption']);
        $this->actingAs($admin)->post(route('bid-admin.approve', $held), ['reason' => 'Synthetic platform approval.'])->assertRedirect();
        $this->assertSame(Redemption::STATUS_APPROVED, $held->fresh()->status);
    }

    private function body(TestResponse $response): string
    {
        $content = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();

        return str_replace('<wbr>', '', $content);
    }
}
