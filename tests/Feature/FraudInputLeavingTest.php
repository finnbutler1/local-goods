<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\EmployeeLeaving;
use App\Services\RedemptionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/** Redemption Fraud Detection is asked exactly the same about someone who left and is in a group (ADR 0061). */
class FraudInputLeavingTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate;

    public function test_the_fraud_ai_never_sees_leaving_or_a_group(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->app->instance(ClaudeClient::class, $claude = FakeClaudeClient::verdict(5, 'clear'));
        $employee = Employee::orderBy('id')->firstOrFail();
        $grind = Merchant::where('name', 'Farragut Grind')->firstOrFail();
        [$lastPayment, $lastLine] = [Redemption::max('id'), DB::table('credit_ledger_entries')->max('id')];

        $first = app(RedemptionService::class)->redeem($employee, $grind, 1265);
        DB::table('merchant_payouts')->where('redemption_id', $first->id)->delete();
        DB::table('credit_ledger_entries')->where('id', '>', $lastLine)->delete();
        DB::table('redemptions')->where('id', '>', $lastPayment)->delete();

        $group = DB::table('employee_groups')->insertGetId(['employer_id' => Employer::orderBy('id')->value('id'), 'name' => 'Zebra group', 'monthly_cents' => 77_700]);
        DB::table('employees')->where('id', $employee->id)->update(['employee_group_id' => $group]);
        app(EmployeeLeaving::class)->left($employee, User::factory()->create());
        $second = app(RedemptionService::class)->redeem($employee->fresh(), $grind, 1265);

        $this->assertTrue($employee->fresh()->hasLeft());
        $this->assertCount(2, $claude->calls);
        $this->assertSame($claude->calls[0], $claude->calls[1]);
        $this->assertSameIgnoringKeyOrder($first->signals, $second->signals);
        foreach (['Zebra', '777', 'left_at', 'group'] as $word) {
            $this->assertStringNotContainsString($word, $claude->calls[1]['user']);
        }
    }
}
