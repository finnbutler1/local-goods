<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Enums\OrganizationKind;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\RedemptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesBuildings;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Redemption Fraud Detection is never told that someone is a resident
 * (ADR 0062). It was only tested on employee-style cases, so a building, or
 * what a gift was for, must not change one letter of what it reads.
 */
class FraudInputBuildingTest extends TestCase
{
    use MakesBuildings, PlacesMerchantsInTheDistrict, RefreshDatabase;

    public function test_the_ai_reads_exactly_the_same_for_a_resident_and_an_employee(): void
    {
        $this->travelTo(Carbon::parse('2026-10-20 12:00', 'America/New_York'));
        $claude = FakeClaudeClient::verdict(5, 'clear');
        $this->app->instance(ClaudeClient::class, $claude);
        $shop = Merchant::create(['name' => 'Example Shop', 'category' => 'cafe', 'address' => '1 Test St NW', ...$this->inTheDistrict()]);
        $building = $this->makeBuilding('Example House', $shop->district_id, 1);
        $resident = $building->employees()->firstOrFail();
        app(CreditLedger::class)->purchase($building, 50000, 'TEST-1');
        app(CreditLedger::class)->allocate($building, $resident, 10000, null, Occasion::MoveIn);
        $lastEntry = DB::table('credit_ledger_entries')->max('id');

        $asResident = app(RedemptionService::class)->redeem($resident->fresh(), $shop, 850);

        // Everything back as it was, and the same organization is an employer that gave a monthly allowance.
        DB::table('merchant_payouts')->delete();
        DB::table('credit_ledger_entries')->where('id', '>', $lastEntry)->delete();
        DB::table('redemptions')->delete();
        DB::table('employers')->update(['kind' => OrganizationKind::Employer->value, 'name' => 'Example Employer']);
        DB::table('credit_allocations')->update(['occasion' => Occasion::Monthly->value]);
        $asEmployee = app(RedemptionService::class)->redeem($resident->fresh(), $shop, 850);

        $this->assertSame(Redemption::STATUS_APPROVED, $asEmployee->fresh()->status);
        $this->assertCount(2, $claude->calls);
        $this->assertSame($claude->calls[0]['system'], $claude->calls[1]['system']);
        $this->assertSame($claude->calls[0]['user'], $claude->calls[1]['user']);
        $this->assertSame($asResident->signals, $asEmployee->signals);
        foreach (['resident', 'building', 'move_in', 'move-in', 'renewal', 'referral', 'Example House'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $claude->calls[0]['user']);
        }
    }
}
