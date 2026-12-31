<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Enums\Role;
use App\Models\Correction;
use App\Models\CreditAllocation;
use App\Models\CreditPurchase;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\TwoTenants;
use Tests\TestCase;

/**
 * ADR 0047 step 1: a second HR admin (tenant B) works only on their own
 * employer. Tenant A (Meridian) has the lower ids, so before step 1 B's HR
 * admin got Meridian everywhere. Another employer's purchase answers 404 and
 * nothing of it changes.
 */
class EmployerTenantMembershipTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate, TwoTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();
    }

    public function test_b_sees_only_its_own_dashboard_and_payroll(): void
    {
        $hr = $this->tenantUser('B', Role::EmployerAdmin);

        $this->actingAs($hr)->get('/employer')->assertOk()
            ->assertSee(self::MARKER_B.' Employer')->assertSee(self::MARKER_B.'PUR2')
            ->assertDontSee('Meridian Policy Group')->assertDontSee(self::MARKER_A.'PUR1');

        $csv = $this->actingAs($hr)->get('/employer/payroll.csv?from=2020-01-01&to=2030-12-31');
        $csv->assertOk();
        $body = $csv->baseResponse instanceof StreamedResponse ? $csv->streamedContent() : $csv->getContent();
        $this->assertStringContainsString('37.19', $body, "B's allocations");
        $this->assertStringNotContainsString('43.21', $body, "A's allocation");

        $own = $this->tenantIds('B')['purchase'];
        $this->actingAs($hr)->getJson("/employer/purchases/{$own}/status")->assertOk()->assertJson(['status' => 'pending']);
    }

    public function test_b_gives_and_asks_for_refunds_from_its_own_employer_only(): void
    {
        $hr = $this->tenantUser('B', Role::EmployerAdmin);
        $employerB = $this->tenants['B']['employer'];
        $employerA = $this->tenants['A']['employer'];
        $ownEmployee = $employerB->employees()->orderBy('id')->value('id');
        $aAllocations = CreditAllocation::where('employer_id', $employerA->id)->count();

        $this->actingAs($hr)->post('/employer/allocations', ['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => Occasion::Recognition->value,
            'amount' => '1.00', 'employee_id' => $ownEmployee])->assertRedirect();
        $this->assertSame(1, CreditAllocation::where('employer_id', $employerB->id)->where('employee_id', $ownEmployee)->where('amount_cents', 100)->count());
        $this->assertSame($aAllocations, CreditAllocation::where('employer_id', $employerA->id)->count());

        // A's employee isn't B's to give to.
        $aEmployee = $employerA->employees()->orderBy('id')->value('id');
        $this->actingAs($hr)->post('/employer/allocations', ['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => Occasion::Recognition->value,
            'amount' => '1.00', 'employee_id' => $aEmployee]);
        $this->assertSame(0, CreditAllocation::where('employee_id', $aEmployee)->where('amount_cents', 100)->count());

        $this->actingAs($hr)->post('/employer/corrections', ['reason' => 'bought_too_much', 'note' => 'Synthetic.'])->assertRedirect();
        $this->assertSame([$employerB->id], Correction::where('type', Correction::TYPE_EMPLOYER_REFUND)->pluck('employer_id')->all());
    }

    public function test_a_purchase_of_another_employer_is_404_and_unchanged(): void
    {
        $purchase = $this->tenantIds('A')['purchase'];
        $before = DB::table('credit_purchases')->where('id', $purchase)->first();
        $hr = $this->tenantUser('B', Role::EmployerAdmin);

        $this->actingAs($hr)->getJson("/employer/purchases/{$purchase}/status")->assertNotFound();
        $this->actingAs($hr)->get("/employer/purchases/{$purchase}/sandbox-return")->assertNotFound();
        $this->actingAs($hr)->postJson("/employer/purchases/{$purchase}/checkout")->assertNotFound();
        $this->actingAs($hr)->post("/employer/purchases/{$purchase}/pay")->assertNotFound();
        $this->actingAs($hr)->post("/employer/purchases/{$purchase}/cancel", ['confirmed' => Confirmations::CANCEL_PURCHASE])->assertNotFound();

        $this->assertEquals($before, DB::table('credit_purchases')->where('id', $purchase)->first());
        $this->assertSame(CreditPurchase::STATUS_PENDING, CreditPurchase::find($purchase)->status);

        // And the other way round: A's HR admin can't touch B's.
        $this->actingAs($this->tenantUser('A', Role::EmployerAdmin))->post('/employer/purchases/'.$this->tenantIds('B')['purchase'].'/pay')->assertNotFound();
        $this->assertSame(CreditPurchase::STATUS_PENDING, CreditPurchase::find($this->tenantIds('B')['purchase'])->status);
    }
}
