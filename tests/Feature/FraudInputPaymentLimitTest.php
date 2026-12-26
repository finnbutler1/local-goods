<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\RedemptionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SetsPaymentLimits;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Redemption Fraud Detection is never told about the automatic limit (ADR
 * 0053): the same payment with the rule off, on, changed, at zero and broken
 * gives the AI byte for byte the same prompt and signals.
 */
class FraudInputPaymentLimitTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate, SetsPaymentLimits;

    public function test_the_fraud_ai_sees_the_same_bytes_whatever_the_limit(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $claude = FakeClaudeClient::verdict(5, 'clear');
        $this->app->instance(ClaudeClient::class, $claude);
        $employee = Employee::orderBy('id')->firstOrFail();
        $grind = Merchant::where('name', 'Farragut Grind')->firstOrFail();
        [$lastRedemption, $lastEntry] = [Redemption::max('id'), DB::table('credit_ledger_entries')->max('id')];
        $this->assertGreaterThan(6000, $employee->balanceCents());

        $limits = [
            'off (as high as it goes)' => [50000, 50000, 'approved'],
            'on' => [5000, 7500, 'under_review'],
            'changed' => [2500, 5000, 'under_review'],
            'zero' => [0, 0, 'under_review'],
            'missing' => [null, null, 'under_review'],
        ];
        $signals = [];
        foreach ($limits as $name => [$payment, $daily, $status]) {
            $payment === null ? DB::table('payment_limit_changes')->delete() : $this->setPaymentLimits($payment, $daily);
            $redemption = app(RedemptionService::class)->redeem($employee->fresh(), $grind, 6000);
            $this->assertSame($status, $redemption->status, $name);
            $signals[] = $redemption->signals;

            // Put everything back, so the next one is scored from the same state.
            DB::table('credit_ledger_entries')->where('id', '>', $lastEntry)->delete();
            DB::table('redemptions')->where('id', '>', $lastRedemption)->delete();
        }

        $this->assertCount(count($limits), $claude->calls);
        $this->assertCount(1, array_unique(array_map(fn ($call) => $call['system']."\0".$call['user'], $claude->calls)), 'Byte for byte the same every time');
        $this->assertCount(1, array_unique(array_map('json_encode', $signals)));
        $this->assertStringNotContainsStringIgnoringCase('limit', $claude->calls[1]['user']);
        // The prompt itself is the frozen one.
        $this->assertSame('8d5e1e70', substr(hash_file('sha256', resource_path('prompts/redemption-fraud-detection.md')), 0, 8));
    }
}
