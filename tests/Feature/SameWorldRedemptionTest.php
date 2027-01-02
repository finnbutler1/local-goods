<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Bid;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\PayCode;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\Districts\DistrictRules;
use App\Services\PayCodes;
use App\Services\RedemptionService;
use Closure;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Money never crosses between the demo world and real organizations (ADR
 * 0047 §7, step 3). DistrictRules::ensureRedeemable refuses, on both
 * channels (order to go and pay code), a payment where the employee's
 * employer and the merchant are in different worlds, and any payment by an
 * employee whose employer runs no district program. A refusal scores
 * nothing, writes no ledger line, redemption or pay code, and accepts no
 * code. The wallet and both pickers list only the same world's merchants.
 */
class SameWorldRedemptionTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate;

    private FakeClaudeClient $claude;

    private Employee $real;

    private Merchant $realShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->claude = FakeClaudeClient::verdict(5, 'clear');
        $this->app->instance(ClaudeClient::class, $this->claude);

        // A real district around Union Station with its own BID, employer, employee and shop.
        $geojson = json_encode(['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'properties' => ['name' => 'Real'],
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[-77.0100, 38.8930], [-77.0000, 38.8930], [-77.0000, 38.9020], [-77.0100, 38.9020], [-77.0100, 38.8930]]]]]]]);
        $district = District::create(['name' => 'Real District Synthetic', 'slug' => 'real-synthetic', 'boundary_geojson' => $geojson,
            'boundary_sha256' => hash('sha256', $geojson), 'description' => 'Synthetic.', 'source_name' => 'Synthetic',
            'source_url' => 'https://example.test/real', 'source_edited_on' => '2026-10-01', 'retrieved_on' => '2026-10-01']);
        $bid = Bid::create(['name' => 'Real BID Synthetic', 'city' => 'Washington, DC', 'district_id' => $district->id]);
        $employer = Employer::create(['district_id' => $district->id, 'name' => 'Real Employer Synthetic',
            'monthly_allowance_cents' => 5000, 'staff_count' => 5]);
        $this->real = Employee::create(['employer_id' => $employer->id, 'display_name' => 'Real Person Synthetic']);
        $this->realShop = Merchant::create(['name' => 'Real Cafe Synthetic', 'category' => 'cafe',
            'address' => '50 Massachusetts Ave NE', 'district_id' => $district->id, 'latitude' => 38.8976, 'longitude' => -77.0062,
            'district_approved_at' => now(), 'live_at' => now()]);

        $ledger = app(CreditLedger::class);
        $ledger->purchase($employer, 10000, 'REAL-1');
        $ledger->allocate($employer, $this->real, 5000);

        $this->assertFalse($employer->fresh()->is_demo);
        $this->assertFalse($this->realShop->fresh()->is_demo);
    }

    private function jordan(): Employee
    {
        return Employee::orderBy('id')->firstOrFail();
    }

    private function grind(): Merchant
    {
        return Merchant::where('name', 'Farragut Grind')->firstOrFail();
    }

    public function test_a_demo_employee_cant_pay_a_real_merchant_on_either_channel(): void
    {
        $this->refusedOnBothChannels($this->jordan(), $this->realShop, DistrictRules::NOT_REDEEMABLE, 'Golden Triangle BID');
    }

    public function test_a_real_employee_cant_pay_a_demo_merchant_on_either_channel(): void
    {
        $this->refusedOnBothChannels($this->real, $this->grind(), DistrictRules::NOT_REDEEMABLE, 'Real District Synthetic');
    }

    public function test_the_world_check_holds_even_when_a_row_was_written_around_the_hooks(): void
    {
        $grind = $this->grind();
        $code = app(PayCodes::class)->issue($this->jordan(), $grind, 500);
        DB::table('merchants')->where('id', $grind->id)->update(['is_demo' => false]);   // bypasses DemoWorld on purpose

        $this->assertFalse($grind->fresh()->is_demo);
        $this->assertFalse(DistrictRules::mayRedeem($this->jordan(), $grind->fresh()));
        $this->noChange(fn () => app(PayCodes::class)->confirm($code->fresh(), $grind->fresh()), 'pay_code');
        $this->assertSame(PayCode::STATUS_ACTIVE, $code->fresh()->status, 'The code is not accepted');
        $this->noChange(fn () => app(RedemptionService::class)->redeem($this->jordan(), $grind->fresh(), 500), 'merchant_id');
    }

    public function test_an_employee_of_an_employer_with_no_district_cant_pay_anywhere(): void
    {
        $loose = Employer::create(['name' => 'No District Synthetic', 'monthly_allowance_cents' => 1000, 'staff_count' => 2]);
        $employee = Employee::create(['employer_id' => $loose->id, 'display_name' => 'No District Person']);
        $ledger = app(CreditLedger::class);
        $ledger->purchase($loose, 5000, 'LOOSE-1');
        $ledger->allocate($loose, $employee, 2000);

        foreach ([$this->grind(), $this->realShop] as $shop) {
            $this->assertFalse(DistrictRules::mayRedeem($employee, $shop));
            $this->noChange(fn () => app(RedemptionService::class)->redeem($employee, $shop, 500), 'merchant_id', DistrictRules::NO_PROGRAM);
            $this->noChange(fn () => app(PayCodes::class)->issue($employee, $shop, 500), 'pay_merchant_id', DistrictRules::NO_PROGRAM);
        }
        $this->assertSame(0, Merchant::redeemableFor($employee)->count());
    }

    public function test_the_wallet_and_both_pickers_list_only_the_same_worlds_merchants(): void
    {
        $this->assertSame([], Merchant::redeemableFor($this->jordan())->where('is_demo', false)->pluck('name')->all());
        $this->assertSame(['Real Cafe Synthetic'], Merchant::redeemableFor($this->real)->pluck('name')->all());

        $this->signIn(Role::Employee);
        $this->get('/explore')->assertOk()->assertSee('Farragut Grind')->assertDontSee('Real Cafe Synthetic');
        $this->get('/pay')->assertOk()->assertSee('Farragut Grind')->assertDontSee('Real Cafe Synthetic');

        $user = User::factory()->role(Role::Employee)->create(['name' => 'Real Person Synthetic']);
        $this->real->update(['user_id' => $user->id]);
        OrganizationMembership::ensure($user, Role::Employee, $this->real->employer);
        foreach (['/explore', '/pay', '/shops/'.$this->realShop->id] as $page) {
            $this->actingAs($user)->get($page)->assertOk()->assertSee('Real Cafe Synthetic')->assertDontSee('Farragut Grind');
        }
        // The other world's shop, by its address.
        $this->get('/shops/'.$this->grind()->id)->assertNotFound()->assertDontSee('Farragut Grind');
    }

    public function test_payments_inside_each_world_are_unchanged(): void
    {
        $demo = app(RedemptionService::class)->redeem($this->jordan(), $this->grind(), 500);
        $this->assertTrue($demo->isApproved());

        $code = app(PayCodes::class)->issue($this->real, $this->realShop, 700);
        $paid = app(PayCodes::class)->confirm($code, $this->realShop);
        $this->assertTrue($paid->isApproved());
        $this->assertCount(2, $this->claude->calls);
    }

    private function refusedOnBothChannels(Employee $employee, Merchant $shop, string $message, string $district): void
    {
        $expected = str_replace(':district', $district, $message);

        $this->assertFalse(DistrictRules::mayRedeem($employee, $shop));
        $this->noChange(fn () => app(RedemptionService::class)->redeem($employee, $shop, 500), 'merchant_id', $expected);
        $this->noChange(fn () => app(PayCodes::class)->issue($employee, $shop, 500), 'pay_merchant_id', $expected);

        // A code issued at a shop of its own world is still refused at the other world's counter.
        $own = $employee->is($this->real) ? $this->realShop : $this->grind();
        $code = app(PayCodes::class)->issue($employee, $own, 500);
        $this->noChange(fn () => app(PayCodes::class)->confirm($code, $shop), 'pay_code', $expected);
        $this->assertSame(PayCode::STATUS_ACTIVE, $code->fresh()->status, 'The code is not accepted');
        $this->assertCount(0, $this->claude->calls, 'Nothing reaches Redemption Fraud Detection');
    }

    /** The call is refused on $field and writes no ledger line, redemption or pay code. */
    private function noChange(Closure $pay, string $field, ?string $message = null): void
    {
        $counts = fn () => [DB::table('credit_ledger_entries')->count(), DB::table('redemptions')->count(), DB::table('pay_codes')->count(),
            DB::table('merchant_payouts')->count()];
        $before = $counts();

        try {
            $pay();
            $this->fail('The payment should be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
            if ($message !== null) {
                $this->assertSame([$message], $e->errors()[$field]);
            }
        }

        $this->assertSame($before, $counts(), 'Nothing was charged, held or written');
    }
}
