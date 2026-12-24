<?php

namespace Tests\Concerns;

use App\Enums\Role;
use App\Models\BidProgramFeePayment;
use App\Models\Correction;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\MerchantPayout;
use App\Models\Redemption;
use App\Models\StripeChange;
use App\Models\StripeShortfallSettlement;
use App\Services\Ai\ClaudeClient;
use App\Services\Corrections\CorrectionDecisions;
use App\Services\CreditLedger;
use App\Services\Payments\OpenShortfalls;
use App\Services\Payments\ShortfallSettlements;
use App\Services\Payments\StripeReconciliation;
use App\Services\RedemptionService;
use App\Services\Solvency\SolvencyCheck;
use App\Services\Solvency\SolvencyHistory;
use App\Support\StripeEnvironment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Tests\Fakes\FakeClaudeClient;

/**
 * A new synthetic employer with two employees and no history, so every ledger
 * line in a test is one the test made (ADR 0051): refunds and disputes. Use with
 * MakesCorrections and UsesFakeStripe, after the seed and fakeStripe(). The
 * clock moves a minute before each step, so the replayed history sees each one.
 */
trait MakesDashboardRefunds
{
    protected Employer $acme;

    protected int $firstLine;

    protected function newEmployer(): void
    {
        $this->acme = Employer::create(['district_id' => District::default()->id, 'name' => 'Example Employer (synthetic)', 'monthly_allowance_cents' => 5000, 'staff_count' => 2]);
        foreach (['Synthetic Employeeone', 'Synthetic Employeetwo'] as $name) {
            Employee::create(['employer_id' => $this->acme->id, 'display_name' => $name]);
        }
        $this->firstLine = (int) CreditLedgerEntry::max('id');
    }

    protected function employee(int $n = 0): Employee
    {
        return $this->acme->employees()->orderBy('id')->get()[$n];
    }

    /** A purchase paid through Stripe's webhook. */
    protected function buy(int $cents, ?Employer $employer = null): CreditPurchase
    {
        $this->travel(1)->minutes();
        [$purchase, $intent] = $this->unpaid($cents, $employer);
        $this->postWebhook($this->stripeEvent('payment_intent.succeeded', $intent))->assertOk()->assertJsonPath('outcome', 'paid: '.$purchase->reference);

        return $purchase->fresh();
    }

    /** @return array{0: CreditPurchase, 1: array<string, mixed>} a pending purchase, and the payment Stripe already has for it */
    protected function unpaid(int $cents, ?Employer $employer = null): array
    {
        $purchase = app(CreditLedger::class)->requestPurchase($employer ?? $this->acme, $cents, 'EX-'.(CreditPurchase::max('id') + 1));
        $purchase->forceFill(['payment_token' => 'fake-token-'.$purchase->id])->save();
        $intent = $this->stripe->paymentIntents[] = ['id' => 'pi_test_ex'.$purchase->id, 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => $purchase->totalCents(),
            'amount_received' => $purchase->totalCents(), 'currency' => 'usd', 'latest_charge' => 'ch_test_ex'.$purchase->id,
            'metadata' => ['lg_purchase_token' => $purchase->payment_token] + StripeEnvironment::tag()];

        return [$purchase, $intent];
    }

    protected function give(int $cents, int $n = 0): void
    {
        app(CreditLedger::class)->allocate($this->acme->fresh(), $this->employee($n), $cents);
    }

    protected function spend(int $cents, int $n = 0): Redemption
    {
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(10, 'clear'));

        return app(RedemptionService::class)->redeem($this->employee($n), $this->farragut(), $cents);
    }

    /** A refund made by hand: Stripe has it, with none of our metadata. */
    protected function dashboardRefund(CreditPurchase|string $payment, int $cents, array $with = []): string
    {
        $id = 're_test_dash'.(count($this->stripe->refunds) + 1);
        $this->stripe->refunds[] = $with + ['id' => $id, 'object' => 'refund', 'amount' => $cents, 'currency' => 'usd',
            'payment_intent' => is_string($payment) ? $payment : 'pi_test_ex'.$payment->id, 'charge' => null, 'status' => 'succeeded',
            'balance_transaction' => 'txn_'.$id, 'failure_balance_transaction' => null, 'metadata' => [], 'created' => time() + count($this->stripe->refunds)];

        return $id;
    }

    protected function stripeRefund(string $id): array
    {
        return collect($this->stripe->refunds)->firstWhere('id', $id);
    }

    protected function changeRefund(string $id, array $with): void
    {
        $this->stripe->refunds = array_map(fn ($r) => $r['id'] === $id ? $with + $r : $r, $this->stripe->refunds);
    }

    protected function refundEvent(string $id, string $type = 'refund.created'): array
    {
        return $this->stripeEvent($type, $this->stripeRefund($id));
    }

    /** Sends the event and gives back the outcome. */
    protected function tell(string $id, string $type = 'refund.created'): string
    {
        $this->travel(1)->minutes();

        return $this->postWebhook($this->refundEvent($id, $type))->assertOk()->json('outcome');
    }

    protected function failsInStripe(string $id): string
    {
        $this->changeRefund($id, ['status' => 'failed', 'failure_reason' => 'expired_or_canceled_card', 'failure_balance_transaction' => 'txn_back_'.$id]);

        return $this->tell($id, 'refund.failed');
    }

    /**
     * The cardholder disputes $cents: Stripe's shape from the trial, with its
     * $15.00 fee on the same movement but listed apart. An inquiry moves nothing.
     */
    protected function dispute(CreditPurchase|string $payment, int $cents, string $status = 'needs_response'): string
    {
        $id = 'dp_test_'.(count($this->stripe->disputes) + 1);
        $this->stripe->disputes[] = ['id' => $id, 'object' => 'dispute', 'amount' => $cents, 'currency' => 'usd', 'status' => $status, 'reason' => 'fraudulent',
            'payment_intent' => is_string($payment) ? $payment : 'pi_test_ex'.$payment->id, 'charge' => null, 'metadata' => [], 'created' => time() + count($this->stripe->disputes),
            'balance_transactions' => str_starts_with($status, 'warning_') ? [] : [$this->disputeMove($id, -$cents, 1500)]];

        return $id;
    }

    protected function disputeMove(string $id, int $cents, int $fee): array
    {
        return ['id' => 'txn_'.($cents < 0 ? 'out_' : 'back_').$id, 'object' => 'balance_transaction', 'amount' => $cents, 'fee' => $fee, 'net' => $cents - $fee, 'currency' => 'usd', 'created' => time()];
    }

    protected function changeDispute(string $id, array $with): void
    {
        $this->stripe->disputes = array_map(fn ($d) => $d['id'] === $id ? $with + $d : $d, $this->stripe->disputes);
    }

    protected function stripeDispute(string $id): array
    {
        return collect($this->stripe->disputes)->firstWhere('id', $id);
    }

    /** Sends a dispute event and gives back the outcome. */
    protected function tellDispute(string $id, string $type = 'charge.dispute.created'): string
    {
        $this->travel(1)->minutes();

        return $this->postWebhook($this->stripeEvent($type, $this->stripeDispute($id)))->assertOk()->json('outcome');
    }

    protected function won(string $id): string
    {
        $dispute = $this->stripeDispute($id);
        $this->changeDispute($id, ['status' => 'won', 'balance_transactions' => [...$dispute['balance_transactions'], $this->disputeMove($id, $dispute['amount'], 0)]]);
        $outcome = $this->tellDispute($id, 'charge.dispute.funds_reinstated');
        $this->tellDispute($id, 'charge.dispute.closed');

        return $outcome;
    }

    protected function lost(string $id): string
    {
        $this->changeDispute($id, ['status' => 'lost']);

        return $this->tellDispute($id, 'charge.dispute.closed');
    }

    protected function settle(string $refundId, string $method, int $cents, ?string $key = null, ?int $reviewed = null): StripeShortfallSettlement
    {
        $this->travel(1)->minutes();
        $change = StripeChange::where('stripe_id', $refundId)->sole();

        return app(ShortfallSettlements::class)->settle($change, $method, $cents, 'Example reason (synthetic).', $this->admin(),
            $reviewed ?? OpenShortfalls::of($change->id)['open'], $key ?? (string) Str::uuid());
    }

    /** @return list<string> every ledger line the test made, in order: "employer purchase +100.00" */
    protected function allLines(): array
    {
        return DB::table('credit_ledger_entries')->where('id', '>', $this->firstLine)->orderBy('id')->get()
            ->map(fn ($l) => ($l->employee_id ? 'employee' : ($l->employer_id ? 'employer' : ($l->merchant_id ? 'merchant' : 'local goods'))).' '.$l->type.' '.sprintf('%+.2f', $l->amount_cents / 100))->all();
    }

    protected function openCents(): int
    {
        return OpenShortfalls::forEmployer($this->acme->id);
    }

    /** No account of any kind below zero, now or at any moment of the replayed history. */
    protected function assertNothingBelowZero(): void
    {
        $this->assertSame([], app(SolvencyCheck::class)->now()->negativeAccounts);
        $running = [];
        foreach (DB::table('credit_ledger_entries')->orderBy('created_at')->orderBy('id')->get() as $l) {
            $account = $l->employee_id.'|'.$l->employer_id.'|'.$l->merchant_id;
            $running[$account] = ($running[$account] ?? 0) + $l->amount_cents;
            $this->assertGreaterThanOrEqual(0, $running[$account], 'Line '.$l->id.' takes an account below zero');
        }
    }

    /** Solvency now and over history, the ledger next to its records, and reconciliation. */
    protected function assertEverythingMatches(int $settledTimes = 0): SolvencyHistory
    {
        $check = app(SolvencyCheck::class);
        $this->assertTrue($check->now()->passes(), (string) $check->now()->problem());
        $history = $check->history();
        $this->assertTrue($history->passed(), $history->summary());
        $this->assertCount($settledTimes, $history->settled);
        $this->assertSame([], app(StripeReconciliation::class)->report()['mismatches']);
        $this->assertNothingBelowZero();

        return $history;
    }

    /** The books are exactly $cents short because of the refund, and nothing else is wrong. */
    protected function assertShortBy(int $cents): void
    {
        $check = app(SolvencyCheck::class);
        $this->assertSame([$cents, 0, $cents], [$check->now()->shortfallCents(), $check->now()->surplusCents(), array_sum(OpenShortfalls::byChange())]);
        $history = $check->history();
        $this->assertFalse($history->passed());
        $this->assertSame([], $history->mismatches);
        $this->assertSame([$check->now()->toArray()], [$history->final->toArray()], 'The replay and the position now agree');
        $this->assertNothingBelowZero();
    }

    protected function sentPayouts(): int
    {
        return (int) MerchantPayout::where('status', MerchantPayout::STATUS_SENT)->sum('amount_cents');
    }

    /** $5,000.00 of fees earned through Stripe: a BID program fee, paid. */
    protected function feesEarned(): BidProgramFeePayment
    {
        config(['payments.bid_program_fee.enabled' => true]);
        $payment = BidProgramFeePayment::create(['district_id' => $this->acme->district_id, 'program_year' => 1, 'period_starts_on' => '2026-10-01', 'period_ends_on' => '2027-09-30',
            'tier' => 'Medium', 'member_businesses' => 10, 'amount_cents' => 500000, 'currency' => 'usd', 'status' => 'pending', 'fee_key' => 'fake-key', 'payment_token' => 'fake-fee-token']);
        $intent = $this->stripe->paymentIntents[] = ['id' => 'pi_test_fee', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 500000, 'amount_received' => 500000,
            'currency' => 'usd', 'latest_charge' => 'ch_test_fee', 'metadata' => ['lg_bid_fee_token' => 'fake-fee-token', 'lg_bid_fee_id' => (string) $payment->id,
                'lg_district_id' => (string) $payment->district_id, 'lg_program_year' => '1'] + StripeEnvironment::tag()];
        $this->postWebhook($this->stripeEvent('payment_intent.succeeded', $intent))->assertOk()->assertJsonPath('outcome', 'paid: BID program fee #'.$payment->id);

        return $payment->fresh();
    }

    protected function askForRefund(Employer $employer): Correction
    {
        return Correction::create(['type' => Correction::TYPE_EMPLOYER_REFUND, 'status' => Correction::STATUS_REQUESTED, 'open_key' => 'employer:'.$employer->id,
            'requested_by_role' => Role::EmployerAdmin->value, 'reason_category' => 'other', 'employer_id' => $employer->id]);
    }

    protected function approve(Correction $request, int $cents): Correction
    {
        return app(CorrectionDecisions::class)->approveEmployerRefund($request, $this->admin(), 'Refund.', $cents);
    }

    protected function assertRefused(callable $do, string $why, string $class = InvalidArgumentException::class): void
    {
        try {
            $do();
        } catch (LogicException $e) {
            $this->assertInstanceOf($class, $e);
            $this->assertStringContainsString($why, $e->getMessage());

            return;
        }
        $this->fail('Not refused: '.$why);
    }
}
