<?php

namespace Tests\Concerns;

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
use Tests\Fakes\FakeClaudeClient;

/**
 * A new synthetic employer with two employees and no history, so every ledger
 * line in a test is one the test made (ADR 0051 step 5). Use with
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
}
