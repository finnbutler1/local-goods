<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditOptOut;
use App\Services\RedemptionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * An employee's choice to stop receiving credits (ADR 0046) never reaches
 * Redemption Fraud Detection: opting out changes nothing the AI sees.
 */
class FraudInputCreditOptOutTest extends TestCase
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

    public function test_the_fraud_ai_sees_the_same_whether_or_not_the_employee_opted_out(): void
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
        app(CreditOptOut::class)->stop($employee, User::factory()->create());

        $second = app(RedemptionService::class)->redeem($employee->fresh(), $grind, 1265);

        $this->assertTrue($employee->fresh()->hasOptedOutOfCredits());
        $this->assertCount(2, $claude->calls);
        $this->assertSame($claude->calls[0]['user'], $claude->calls[1]['user']);
        $this->assertSameIgnoringKeyOrder($first->signals, $second->signals);
        foreach (['opted', 'opt_out', 'receiving'] as $word) {
            $this->assertStringNotContainsString($word, $claude->calls[0]['user']);
        }
    }
}
