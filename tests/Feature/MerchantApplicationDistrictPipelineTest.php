<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Merchant;
use App\Models\MerchantApplication;
use App\Services\Districts\MerchantApplications;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesEmployerApplications;
use Tests\TestCase;

/**
 * A merchant application goes live in the district it was sent to (ADR
 * 0047 step 9): that district's BID, or none where the district has no BID
 * row (decision 15), and its world (demo or real) from the district. Review
 * stays scoped: the district's BID admin only when it has a BID row, the
 * platform admin any; another district's application is 404.
 */
class MerchantApplicationDistrictPipelineTest extends TestCase
{
    use FakesDcAddresses;
    use MakesApplications;
    use MakesEmployerApplications;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();
        $this->eligibilityReply();
    }

    private function liveIn(District $district, string $name): Merchant
    {
        [$application] = $this->apply(['business_name' => $name, 'contact_email' => strtolower(str_replace(' ', '', $name)).'@example.com'], $district);
        $pipeline = app(MerchantApplications::class);
        $application = $pipeline->runCheck($application, $this->platformAdmin());
        $application = $pipeline->approve($application, $this->platformAdmin(), 'Independent, inside the district.', $this->reviewed($application));
        $pipeline->startOnboarding($application);

        return Merchant::where('name', $name)->sole();
    }

    public function test_go_live_puts_the_merchant_in_the_chosen_district_with_its_bid(): void
    {
        $real = $this->realDistrict(open: false, slug: 'gt-shops');

        $merchant = $this->liveIn($real, 'Hollow Reed Books');

        $this->assertSame($real->id, (int) $merchant->district_id);
        $this->assertNotNull($merchant->district->bid, 'Its BID is the district\'s BID row');
        $this->assertFalse($merchant->is_demo, 'Its world comes from the district');
        $this->assertNotNull($merchant->district_approved_at);
    }

    public function test_a_district_with_no_bid_row_gives_a_merchant_with_no_bid(): void
    {
        $noBid = $this->realDistrict(withBid: false, open: false, slug: 'gt-nobid');

        $merchant = $this->liveIn($noBid, 'Quiet Loom Tailors');

        $this->assertSame($noBid->id, (int) $merchant->district_id);
        $this->assertNull($merchant->district->bid);
        $this->assertFalse($merchant->is_demo);
    }

    public function test_the_demo_district_still_gets_the_demo_bid(): void
    {
        $merchant = $this->liveIn(District::default(), 'Pinwheel Bakery');

        $this->assertSame(District::default()->id, (int) $merchant->district_id);
        $this->assertNotNull($merchant->district->bid);
        $this->assertTrue($merchant->is_demo);
    }

    public function test_review_is_scoped_to_the_district_and_a_no_bid_district_is_platform_admin_only(): void
    {
        $real = $this->realDistrict(open: false, slug: 'gt-review');
        $noBid = $this->realDistrict(withBid: false, open: false, slug: 'gt-review-nobid');
        [$inReal] = $this->apply(['business_name' => 'Real Shop'], $real);
        [$inDemo] = $this->apply(['business_name' => 'Demo Shop', 'contact_email' => 'demo@example.com'], District::default());
        [$inNoBid] = $this->apply(['business_name' => 'No BID Shop', 'contact_email' => 'nobid@example.com'], $noBid);

        $realAdmin = $this->bidAdminOf($real, 'Robin Real');
        $this->actingAs($realAdmin)->get(route('bid-admin.applications.show', $inReal))->assertOk();
        $this->actingAs($realAdmin)->get(route('bid-admin.applications.show', $inDemo))->assertNotFound();
        $this->actingAs($realAdmin)->post(route('bid-admin.applications.check', $inDemo))->assertNotFound();
        $this->actingAs($realAdmin)->get(route('bid-admin.applications'))->assertOk()->assertSee('Real Shop')->assertDontSee('Demo Shop')->assertDontSee('No BID Shop');

        $demoAdmin = $this->bidAdminOf(District::default(), 'Dana Demo');
        $this->actingAs($demoAdmin)->get(route('bid-admin.applications.show', $inReal))->assertNotFound();
        $this->actingAs($demoAdmin)->get(route('bid-admin.applications'))->assertOk()->assertSee('Demo Shop')->assertDontSee('Real Shop');

        $noBidAdmin = $this->bidAdminOf($noBid, 'Nico Nobid');
        $this->actingAs($noBidAdmin)->get(route('bid-admin.applications.show', $inNoBid))->assertNotFound();
        $this->actingAs($noBidAdmin)->post(route('bid-admin.applications.check', $inNoBid))->assertNotFound();
        $this->actingAs($noBidAdmin)->get(route('bid-admin.applications'))->assertOk()->assertSee('data-no-bid-partner', false)->assertDontSee('No BID Shop');
        $this->assertSame(MerchantApplication::APPLIED, $inNoBid->fresh()->status);

        $platform = $this->platformAdmin();
        $this->actingAs($platform)->get(route('bid-admin.applications'))->assertOk()
            ->assertSee('Real Shop')->assertSee('Demo Shop')->assertSee('No BID Shop')->assertSee($noBid->name);
        $this->actingAs($platform)->post(route('bid-admin.applications.check', $inNoBid))->assertSessionHas('status');
        $this->actingAs($platform)->post(route('bid-admin.applications.approve', $inNoBid), ['reason' => 'Independent, inside the district.', ...$this->checklistFields($inNoBid)])->assertSessionHas('status');
        $this->assertSame(MerchantApplication::BID_APPROVED, $inNoBid->fresh()->status);
    }
}
