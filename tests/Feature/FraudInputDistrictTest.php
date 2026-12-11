<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Bid;
use App\Models\District;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\RedemptionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Districts (ADR 0031) never reach Redemption Fraud Detection: a merchant's
 * district, coordinates and approval dates change nothing the AI sees. Nor
 * does a second district with its own BID and BID admin (ADR 0047 step 2):
 * no district, BID or membership field reaches signals or the AI. Nor does
 * the demo/real flag (ADR 0047 step 3): the AI input for a demo merchant is
 * byte for byte what it was before is_demo existed, and the same in a real
 * world.
 */
class FraudInputDistrictTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-20 12:00', 'America/New_York'));
        $this->seed(DatabaseSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_fraud_ai_sees_the_same_whatever_the_merchant_location(): void
    {
        $claude = FakeClaudeClient::verdict(5, 'clear');
        $this->app->instance(ClaudeClient::class, $claude);
        $employee = Employee::orderBy('id')->firstOrFail();
        $grind = Merchant::where('name', 'Farragut Grind')->firstOrFail();
        $lastRedemption = Redemption::max('id');
        $lastEntry = DB::table('credit_ledger_entries')->max('id');

        $first = app(RedemptionService::class)->redeem($employee, $grind, 1265);

        DB::table('merchant_payouts')->where('redemption_id', $first->id)->delete();
        DB::table('credit_ledger_entries')->where('id', '>', $lastEntry)->delete();
        DB::table('redemptions')->where('id', '>', $lastRedemption)->delete();
        // Another point inside the district, approved and live at other times.
        $grind->update(['latitude' => 38.9037, 'longitude' => -77.0405, 'district_approved_at' => now()->subYear(), 'live_at' => now()->subMonth()]);

        $second = app(RedemptionService::class)->redeem($employee->fresh(), $grind->fresh(), 1265);

        $this->assertCount(2, $claude->calls);
        $this->assertSame($claude->calls[0]['user'], $claude->calls[1]['user']);
        $this->assertSameIgnoringKeyOrder($first->signals, $second->signals);

        foreach (['district', 'latitude', 'longitude', 'live_at', 'approved', '38.90', '-77.0'] as $word) {
            $this->assertStringNotContainsString($word, $claude->calls[0]['user']);
        }
    }

    public function test_a_second_district_with_its_own_bid_and_admin_changes_nothing_the_ai_sees(): void
    {
        $claude = FakeClaudeClient::verdict(5, 'clear');
        $this->app->instance(ClaudeClient::class, $claude);
        $employee = Employee::orderBy('id')->firstOrFail();
        $grind = Merchant::where('name', 'Farragut Grind')->firstOrFail();
        $lastRedemption = Redemption::max('id');
        $lastEntry = DB::table('credit_ledger_entries')->max('id');

        $first = app(RedemptionService::class)->redeem($employee, $grind, 1265);

        DB::table('merchant_payouts')->where('redemption_id', $first->id)->delete();
        DB::table('credit_ledger_entries')->where('id', '>', $lastEntry)->delete();
        DB::table('redemptions')->where('id', '>', $lastRedemption)->delete();

        // A second district around Union Station, its BID, a BID admin and a merchant there.
        $geojson = json_encode(['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'properties' => ['name' => 'Second'],
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[-77.0100, 38.8930], [-77.0000, 38.8930], [-77.0000, 38.9020], [-77.0100, 38.9020], [-77.0100, 38.8930]]]]]]]);
        $second = District::create(['name' => 'Second District Synthetic', 'slug' => 'second-synthetic', 'boundary_geojson' => $geojson,
            'boundary_sha256' => hash('sha256', $geojson), 'description' => 'Synthetic.', 'source_name' => 'Synthetic',
            'source_url' => 'https://example.test/second', 'source_edited_on' => '2026-10-01', 'retrieved_on' => '2026-10-01']);
        $bid = Bid::create(['name' => 'Second BID Synthetic', 'city' => 'Washington, DC', 'district_id' => $second->id]);
        OrganizationMembership::ensure(User::factory()->role(Role::BidAdmin)->create(), Role::BidAdmin, $second);
        Merchant::create(['bid_id' => $bid->id, 'name' => 'Second Cafe Synthetic', 'category' => 'cafe', 'address' => '50 Massachusetts Ave NE',
            'district_id' => $second->id, 'latitude' => 38.8976, 'longitude' => -77.0062, 'district_approved_at' => now(), 'live_at' => now()]);

        $again = app(RedemptionService::class)->redeem($employee->fresh(), $grind->fresh(), 1265);

        $this->assertCount(2, $claude->calls);
        $this->assertSame($claude->calls[0]['system'], $claude->calls[1]['system']);
        $this->assertSame($claude->calls[0]['user'], $claude->calls[1]['user']);
        $this->assertSameIgnoringKeyOrder($first->signals, $again->signals);

        foreach (['district', 'bid_id', 'membership', 'organization', 'golden-triangle', 'second-synthetic', 'Second', 'Golden Triangle'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $claude->calls[1]['user']);
            $this->assertStringNotContainsStringIgnoringCase($word, json_encode($again->signals));
        }
    }

    /**
     * tests/Fixtures/fraud/demo-merchant-ai-input.json was recorded from this
     * exact redemption before the is_demo column existed (ADR 0047 step 3).
     */
    public function test_is_demo_never_reaches_the_ai_and_the_input_is_unchanged(): void
    {
        $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/fraud/demo-merchant-ai-input.json')), true, flags: JSON_THROW_ON_ERROR);
        $claude = FakeClaudeClient::verdict(5, 'clear');
        $this->app->instance(ClaudeClient::class, $claude);
        $employee = Employee::orderBy('id')->firstOrFail();
        $grind = Merchant::where('name', 'Farragut Grind')->firstOrFail();
        $this->assertTrue($grind->is_demo);
        $lastRedemption = Redemption::max('id');
        $lastEntry = DB::table('credit_ledger_entries')->max('id');

        $demo = app(RedemptionService::class)->redeem($employee, $grind, 1265);

        $this->assertSame($fixture['system'], $claude->calls[0]['system'], 'The system prompt is what it was before step 3');
        $this->assertSame($fixture['user'], $claude->calls[0]['user'], 'The AI input is what it was before step 3');
        $this->assertSameIgnoringKeyOrder($fixture['signals'], $demo->signals);

        DB::table('merchant_payouts')->where('redemption_id', $demo->id)->delete();
        DB::table('credit_ledger_entries')->where('id', '>', $lastEntry)->delete();
        DB::table('redemptions')->where('id', '>', $lastRedemption)->delete();
        // The whole world made real at once, around the model hooks (a consistent world, not a mix).
        foreach (['districts', 'bids', 'employers', 'merchants'] as $table) {
            DB::table($table)->update(['is_demo' => false]);
        }

        $real = app(RedemptionService::class)->redeem($employee->fresh(), $grind->fresh(), 1265);

        $this->assertFalse($grind->fresh()->is_demo);
        $this->assertCount(2, $claude->calls);
        $this->assertSame($claude->calls[0]['user'], $claude->calls[1]['user']);
        $this->assertSameIgnoringKeyOrder($demo->signals, $real->signals);
        foreach (['is_demo', 'demo', 'real', 'world', 'fictional'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $claude->calls[1]['user']);
            $this->assertStringNotContainsStringIgnoringCase($word, json_encode($real->signals));
        }
    }
}
