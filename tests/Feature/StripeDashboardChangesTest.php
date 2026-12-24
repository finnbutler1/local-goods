<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Correction;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Models\MerchantPayout;
use App\Services\Corrections\CorrectionDecisions;
use App\Services\CreditLedger;
use App\Services\Payments\OperatingAccountSetup;
use App\Services\Payments\OperatingSweeps;
use App\Services\Payments\StripeReconciliation;
use App\Services\Solvency\SolvencyCheck;
use App\Support\StripeEnvironment;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * Money changed in the Stripe Dashboard, not through the app (ADR 0051):
 * refunds, disputes, reversals and payouts. Each test says what the ledger
 * or reconciliation must show; the names starting test_control_ check the
 * set-up itself. Synthetic data and a fake Stripe only.
 */
class StripeDashboardChangesTest extends TestCase
{
    use MakesCorrections;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use UsesFakeStripe;

    private Employer $employer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->withoutSeededCorrections();
        $this->fakeStripe();
        $this->employer = Employer::orderBy('id')->firstOrFail();
    }

    // Refunds of a credit purchase

    public function test_a_full_dashboard_refund_takes_the_unspent_credits_back(): void
    {
        $before = $this->employer->balanceCents();
        $purchase = $this->bought(10000);

        $this->refundEvent('refund.created', $this->dashboardRefund($purchase, 10000));

        $this->assertSame($before, $this->employer->balanceCents(), 'The $100.00 left Stripe, so its credits are gone too.');
    }

    public function test_a_partial_dashboard_refund_takes_exactly_its_amount(): void
    {
        $before = $this->employer->balanceCents();
        $purchase = $this->bought(10000);

        $this->refundEvent('refund.created', $this->dashboardRefund($purchase, 3000));

        $this->assertSame($before + 7000, $this->employer->balanceCents());
    }

    public function test_a_dashboard_refund_that_later_fails_gives_the_credits_back(): void
    {
        $purchase = $this->bought(10000);
        $bought = $this->employer->balanceCents();
        $refund = $this->dashboardRefund($purchase, 4000);

        $this->refundEvent('refund.created', $refund);
        $this->assertSame($bought - 4000, $this->employer->balanceCents(), 'Taken when the refund was made');

        $this->stripe->refunds[0] = ['status' => 'failed', 'failure_reason' => 'expired_or_canceled_card', 'failure_balance_transaction' => 'txn_test_back'] + $refund;
        $this->refundEvent('refund.failed', $this->stripe->refunds[0]);
        $this->assertSame($bought, $this->employer->balanceCents(), 'Given back when it failed');
    }

    public function test_a_dashboard_refund_of_a_purchase_with_a_fee_takes_the_fee_back_too(): void
    {
        config(['payments.platform_fee_percent' => '2.5']);
        $credits = $this->employer->balanceCents();
        $fees = $this->platformCents();
        $purchase = $this->bought(10000);
        $this->assertSame(10250, $purchase->totalCents());

        $this->refundEvent('refund.created', $this->dashboardRefund($purchase, 10250));

        $this->assertSame([$credits, $fees], [$this->employer->balanceCents(), $this->platformCents()]);
    }

    public function test_a_refund_that_arrives_before_its_payment_still_counts(): void
    {
        $before = $this->employer->balanceCents();
        $purchase = app(CreditLedger::class)->requestPurchase($this->employer, 10000, 'MPG-STRIPE-LATE');
        $purchase->forceFill(['payment_token' => 'fake-token-late'])->save();
        $intent = ['id' => 'pi_test_late', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 10000, 'amount_received' => 10000,
            'currency' => 'usd', 'latest_charge' => 'ch_test_late', 'metadata' => ['lg_purchase_token' => 'fake-token-late'] + StripeEnvironment::tag()];
        $this->stripe->paymentIntents[] = $intent;
        $refund = ['payment_intent' => 'pi_test_late', 'charge' => 'ch_test_late'] + $this->dashboardRefund($purchase, 10000);
        $this->stripe->refunds[0] = $refund;

        $this->refundEvent('refund.created', $refund);
        $this->postWebhook($this->stripeEvent('payment_intent.succeeded', $intent))->assertOk();

        $this->assertTrue($purchase->fresh()->isStripe(), 'The payment itself was recorded');
        $this->assertSame($before, $this->employer->balanceCents());
    }

    public function test_a_refund_bigger_than_the_unspent_balance_is_a_visible_shortfall_never_a_negative_balance(): void
    {
        $this->spendDownTo(3000);
        $shopper = $this->shopper();
        $employeeCents = $shopper->balanceCents();
        $purchase = CreditPurchase::where('status', CreditPurchase::STATUS_PAID)->sole();

        $this->refundEvent('refund.created', $this->dashboardRefund($purchase, 10000));

        $this->assertSame($employeeCents, $shopper->fresh()->balanceCents(), 'Never taken from an employee');
        $this->assertSame(0, $this->employer->balanceCents(), 'All $30.00 left is taken, and no more');
        $this->assertSame(7000, app(SolvencyCheck::class)->now()->shortfallCents(), 'The missing $70.00 shows');
    }

    // Disputes

    public function test_an_opened_dispute_takes_the_credits_at_once(): void
    {
        $purchase = $this->bought(10000);
        $bought = $this->employer->balanceCents();

        $this->disputeEvents(['charge.dispute.created', 'charge.dispute.funds_withdrawn'], $this->dispute($purchase, 10000, 'needs_response'));

        $this->assertSame($bought - 10000, $this->employer->balanceCents());
    }

    public function test_a_won_dispute_gives_the_credits_back(): void
    {
        $purchase = $this->bought(10000);
        $bought = $this->employer->balanceCents();

        $this->disputeEvents(['charge.dispute.created', 'charge.dispute.funds_withdrawn'], $this->dispute($purchase, 10000, 'needs_response'));
        $this->assertSame($bought - 10000, $this->employer->balanceCents(), 'Taken while it is open');

        $this->disputeEvents(['charge.dispute.funds_reinstated', 'charge.dispute.closed'], $this->dispute($purchase, 10000, 'won'));
        $this->assertSame($bought, $this->employer->balanceCents(), 'Back once it is won');
    }

    public function test_a_lost_dispute_takes_the_credits_once(): void
    {
        $purchase = $this->bought(10000);
        $bought = $this->employer->balanceCents();

        $this->disputeEvents(['charge.dispute.created', 'charge.dispute.funds_withdrawn'], $this->dispute($purchase, 10000, 'needs_response'));
        $this->disputeEvents(['charge.dispute.closed'], $this->dispute($purchase, 10000, 'lost'));

        $this->assertSame($bought - 10000, $this->employer->balanceCents());
    }

    public function test_control_an_inquiry_takes_nothing(): void
    {
        $purchase = $this->bought(10000);
        $bought = $this->employer->balanceCents();

        $this->disputeEvents(['charge.dispute.created'], $this->dispute($purchase, 10000, 'warning_needs_response'));

        $this->assertSame($bought, $this->employer->balanceCents());
    }

    // Transfers reversed in the Dashboard

    public function test_control_a_full_reversal_is_owed_again(): void
    {
        $payout = $this->paidOut();
        $owed = $this->farragut()->payableCents();

        $this->reverseInDashboard($payout, 1250);

        $this->assertSame($owed + 1250, $this->farragut()->payableCents());
    }

    public function test_a_partial_reversal_is_owed_again_for_exactly_its_amount(): void
    {
        $payout = $this->paidOut();
        $owed = $this->farragut()->payableCents();

        $this->reverseInDashboard($payout, 500);

        $this->assertSame($owed + 500, $this->farragut()->payableCents(), '$5.00 came back, so $5.00 is owed again');
    }

    public function test_two_partial_reversals_add_up(): void
    {
        $payout = $this->paidOut();
        $owed = $this->farragut()->payableCents();

        $this->reverseInDashboard($payout, 500);
        $this->reverseInDashboard($payout, 300);

        $this->assertSame($owed + 800, $this->farragut()->payableCents());
    }

    public function test_reversing_the_rest_after_an_app_refund_owes_only_the_rest(): void
    {
        $payout = $this->paidOut();
        $owed = $this->farragut()->payableCents();
        app(CorrectionDecisions::class)->approveRedemptionRefund($this->refundRequest($payout->redemption), $this->admin(), 'Refund.', amountCents: 400);
        $this->postWebhook($this->reversedEvent($payout))->assertOk();
        $this->assertSame($owed, $this->farragut()->payableCents(), 'The app refund alone owes the merchant nothing');

        $this->reverseInDashboard($payout, 850);

        $this->assertSame($owed + 850, $this->farragut()->payableCents());
    }

    public function test_a_reversal_that_arrives_before_its_transfer_is_recorded_is_not_lost(): void
    {
        $this->bought(50000);
        $this->onboard();
        $owed = $this->farragut()->payableCents();
        $this->stripe->loseAnswers = 1; // Stripe makes the transfer; its answer never arrives.
        $payout = MerchantPayout::where('redemption_id', $this->cleared(1250)->id)->sole();
        $this->assertSame(MerchantPayout::STATUS_PENDING, $payout->status);
        $transfer = $this->stripe->transfers[0];

        $this->stripe->reverseTransfer($transfer['id'], ['amount' => 1250], 'fake-dashboard-1');
        $this->postWebhook($this->stripeEvent('transfer.reversed', $this->stripe->transfer($transfer['id'])))->assertOk();
        $this->postWebhook($this->stripeEvent('transfer.created', $transfer))->assertOk();

        $this->assertSame($owed + 1250, $this->farragut()->payableCents(), 'Sent and pulled back, so still owed');
    }

    public function test_a_reversed_sweep_is_back_with_the_fees_not_yet_swept(): void
    {
        config(['payments.platform_fee_percent' => '2.5']);
        app(OperatingAccountSetup::class)->create('127.0.0.1');
        $this->bought(6400);
        $earned = $this->platformCents();
        $sweep = app(OperatingSweeps::class)->sweep($this->admin(), 160, 'Fees earned this week', 160);
        $this->assertSame($earned - 160, $this->platformCents());

        $this->stripe->reverseTransfer($sweep->stripe_transfer_id, ['amount' => 160], 'fake-dashboard-2');
        $this->postWebhook($this->stripeEvent('transfer.reversed', $this->stripe->transfer($sweep->stripe_transfer_id)))->assertOk();

        $this->assertSame($earned, $this->platformCents());
    }

    // An app refund that succeeds, fails, then succeeds on retry

    public function test_an_app_refund_that_fails_after_succeeding_is_counted_once_after_a_retry(): void
    {
        $this->bought(10000);
        $request = Correction::create(['type' => Correction::TYPE_EMPLOYER_REFUND, 'status' => Correction::STATUS_REQUESTED, 'open_key' => 'employer:'.$this->employer->id,
            'requested_by_role' => Role::EmployerAdmin->value, 'reason_category' => 'other', 'employer_id' => $this->employer->id]);
        $correction = app(CorrectionDecisions::class)->approveEmployerRefund($request, $this->admin(), 'Refund.', 4000);
        $this->refundEvent('refund.created', $this->stripe->refunds[0]);
        $this->assertSame(Correction::STATUS_COMPLETED, $correction->fresh()->status);

        $this->stripe->refunds[0]['status'] = 'failed';
        $this->refundEvent('refund.failed', $this->stripe->refunds[0]);
        $status = $correction->fresh()->status;
        $this->assertSame(Correction::STATUS_FAILED, $status, 'A refund that came back must be open again, so a person can retry or close it');

        app(CorrectionDecisions::class)->retry($correction->fresh(), $this->admin());
        $this->refundEvent('refund.created', $this->stripe->refunds[1]);

        $this->assertRefundCountedOnce(4000);
    }

    /** Split over two payments: the first part fails late while the second is still waiting, so the refund can be retried. */
    public function test_the_history_check_counts_a_retried_refund_once(): void
    {
        $this->stripePurchase(10000, 'ch_test_A');
        $this->stripePurchase(10000, 'ch_test_B');
        $request = Correction::create(['type' => Correction::TYPE_EMPLOYER_REFUND, 'status' => Correction::STATUS_REQUESTED, 'open_key' => 'employer:'.$this->employer->id,
            'requested_by_role' => Role::EmployerAdmin->value, 'reason_category' => 'other', 'employer_id' => $this->employer->id]);
        $correction = app(CorrectionDecisions::class)->approveEmployerRefund($request, $this->admin(), 'Refund.', 15000);
        $this->assertSame([10000, 5000], array_column($this->stripe->refunds, 'amount'));

        $this->refundEvent('refund.created', $this->stripe->refunds[0]);
        $this->stripe->refunds[0]['status'] = 'failed';
        $this->refundEvent('refund.failed', $this->stripe->refunds[0]);
        $this->assertSame(Correction::STATUS_FAILED, $correction->fresh()->status);

        app(CorrectionDecisions::class)->retry($correction->fresh(), $this->admin());
        $this->assertSame([10000, 5000, 10000], array_column($this->stripe->refunds, 'amount'), 'Only the failed part is sent again');
        $this->refundEvent('refund.created', $this->stripe->refunds[1]);
        $this->refundEvent('refund.created', $this->stripe->refunds[2]);
        $this->assertSame(Correction::STATUS_COMPLETED, $correction->fresh()->status);

        $this->assertRefundCountedOnce(15000);
    }

    // Reconciliation and the daily check

    public function test_control_reconciliation_matches_before_any_dashboard_change(): void
    {
        $this->paidOut();

        $this->assertSame([], $this->mismatches());
    }

    public function test_reconciliation_names_a_dashboard_refund_the_ledger_does_not_have(): void
    {
        $refund = $this->dashboardRefund($this->bought(10000), 10000);

        $this->assertMismatchNames($refund['id']);
    }

    public function test_reconciliation_names_a_dispute_the_ledger_does_not_have(): void
    {
        $dispute = $this->dispute($this->bought(10000), 10000, 'needs_response');

        $this->assertMismatchNames($dispute['id']);
    }

    public function test_reconciliation_names_a_dashboard_reversal_the_ledger_does_not_have(): void
    {
        $payout = $this->paidOut();
        $reversal = $this->stripe->reverseTransfer($payout->stripe_transfer_id, ['amount' => 500], 'fake-dashboard-3');

        $this->assertMismatchNames($reversal['id']);
    }

    public function test_reconciliation_names_a_payout_from_the_platform_balance(): void
    {
        $this->bought(10000);
        $this->stripe->payouts[] = ['id' => 'po_test_bank', 'object' => 'payout', 'amount' => 2500, 'currency' => 'usd', 'status' => 'paid', 'created' => time()];

        $this->assertMismatchNames('po_test_bank');
    }

    public function test_reconciliation_says_so_when_it_could_not_read_everything(): void
    {
        $this->bought(10000);
        for ($i = 0; $i < 300; $i++) {
            $this->stripe->refunds[] = ['id' => 're_test_other_'.$i, 'object' => 'refund', 'amount' => 100, 'currency' => 'usd', 'payment_intent' => 'pi_test_other_'.$i,
                'status' => 'succeeded', 'metadata' => ['lg_env' => 'scratch', 'lg_instance' => 'not-this-one'], 'created' => time()];
        }

        $this->assertFalse(app(StripeReconciliation::class)->report()['complete'] ?? true, 'It stopped at 300 refunds, so it cannot say everything matches');
    }

    public function test_the_money_check_runs_every_day_whatever_the_demo_switch_says(): void
    {
        config(['demo_activity.enabled' => false]);

        $daily = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'money:daily-check') && preg_match('/^\d+ \d+ \* \* \*$/', $e->expression) === 1 && $e->filtersPass($this->app));

        $this->assertCount(1, $daily, 'Solvency and reconciliation are checked daily');
    }

    // Set-up

    private function bought(int $cents): CreditPurchase
    {
        $purchase = $this->stripePurchase($cents);
        $purchase->forceFill(['payment_token' => 'fake-token-'.$purchase->id])->save();
        $this->stripe->paymentIntents[] = ['id' => $purchase->stripe_payment_intent_id, 'object' => 'payment_intent', 'status' => 'succeeded',
            'amount' => $purchase->totalCents(), 'amount_received' => $purchase->totalCents(), 'currency' => 'usd', 'latest_charge' => $purchase->stripe_charge_id,
            'metadata' => ['lg_purchase_token' => $purchase->payment_token] + StripeEnvironment::tag()];

        return $purchase;
    }

    /** A Stripe-paid purchase of $100.00 with everything but $left given to an employee. */
    private function spendDownTo(int $left): void
    {
        $this->bought(10000);
        app(CreditLedger::class)->allocate($this->employer, $this->shopper(), $this->employer->balanceCents() - $left);
        $this->assertSame($left, $this->employer->balanceCents());
        $this->assertTrue(app(SolvencyCheck::class)->now()->passes());
    }

    /** $12.50 at Farragut Grind, sent by Stripe transfer. */
    private function paidOut(): MerchantPayout
    {
        $this->bought(50000);
        $this->onboard();
        $payout = MerchantPayout::where('redemption_id', $this->cleared(1250)->id)->sole();
        $this->assertSame(MerchantPayout::STATUS_SENT, $payout->status);

        return $payout;
    }

    /** A refund made by hand: Stripe has it, with none of our metadata. */
    private function dashboardRefund(CreditPurchase $purchase, int $cents): array
    {
        return $this->stripe->refunds[] = ['id' => 're_test_dashboard_'.count($this->stripe->refunds), 'object' => 'refund', 'amount' => $cents, 'currency' => 'usd',
            'payment_intent' => $purchase->stripe_payment_intent_id, 'charge' => $purchase->stripe_charge_id, 'status' => 'succeeded',
            'balance_transaction' => 'txn_test_refund_'.count($this->stripe->refunds), 'metadata' => [], 'created' => time()];
    }

    private function refundEvent(string $type, array $refund): void
    {
        $this->postWebhook($this->stripeEvent($type, $refund))->assertOk();
    }

    /** The dispute as Stripe has it at this status, with the money it has moved so far. */
    private function dispute(CreditPurchase $purchase, int $cents, string $status): array
    {
        $moved = [];
        if (! str_starts_with($status, 'warning_')) {
            $moved[] = ['id' => 'txn_test_withdrawn', 'object' => 'balance_transaction', 'amount' => -$cents, 'fee' => 1500, 'net' => -$cents - 1500, 'currency' => 'usd'];
        }
        if ($status === 'won') {
            $moved[] = ['id' => 'txn_test_reinstated', 'object' => 'balance_transaction', 'amount' => $cents, 'fee' => 0, 'net' => $cents, 'currency' => 'usd'];
        }
        $dispute = ['id' => 'dp_test_1', 'object' => 'dispute', 'amount' => $cents, 'currency' => 'usd', 'status' => $status, 'reason' => 'fraudulent',
            'charge' => $purchase->stripe_charge_id, 'payment_intent' => $purchase->stripe_payment_intent_id, 'balance_transactions' => $moved, 'metadata' => [], 'created' => time()];

        return $this->stripe->disputes[0] = $dispute;
    }

    /** @param  list<string>  $types */
    private function disputeEvents(array $types, array $dispute): void
    {
        foreach ($types as $type) {
            $this->postWebhook($this->stripeEvent($type, $dispute))->assertOk();
        }
    }

    private function reverseInDashboard(MerchantPayout $payout, int $cents): void
    {
        $this->stripe->reverseTransfer($payout->stripe_transfer_id, ['amount' => $cents], 'fake-dashboard-'.bin2hex(random_bytes(4)));
        $this->postWebhook($this->reversedEvent($payout))->assertOk();
    }

    private function platformCents(): int
    {
        return (int) CreditLedgerEntry::where('platform', true)->sum('amount_cents');
    }

    private function mismatches(): array
    {
        return app(StripeReconciliation::class)->report()['mismatches'];
    }

    private function assertMismatchNames(string $stripeId): void
    {
        $this->assertNotEmpty(array_filter($this->mismatches(), fn ($m) => str_contains($m, $stripeId)), 'Reconciliation says nothing about '.$stripeId);
    }

    private function assertRefundCountedOnce(int $cents): void
    {
        $check = app(SolvencyCheck::class);
        $this->assertSame($cents, $check->now()->refundedCents, 'The position now');
        $this->assertSame($cents, $check->history()->final->refundedCents, 'The replayed history');
        $this->assertTrue($check->history()->passed(), $check->history()->summary());
    }
}
