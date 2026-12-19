<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Correction;
use App\Models\CorrectionAction;
use App\Models\CreditLedgerEntry;
use App\Models\Employer;
use App\Models\MerchantPayout;
use App\Models\OperatingSweep;
use App\Services\Corrections\CorrectionDecisions;
use App\Services\Corrections\CorrectionProcessor;
use App\Services\Payments\MerchantPayouts;
use App\Services\Payments\OperatingAccountSetup;
use App\Services\Payments\OperatingSweeps;
use App\Services\Solvency\SolvencyCheck;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * Money Local Goods sends is sent once (ADR 0048): merchant payouts, sweeps
 * to Local Goods Operating, card refunds and refund reversals. An answer
 * that doesn't settle whether Stripe acted is "unknown", never "refused":
 * the original key is kept and Stripe is asked what it has before any retry.
 */
class StripeSendOnceTest extends TestCase
{
    use MakesCorrections;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use UsesFakeStripe;

    /** 2.5% platform fee on a $64.00 purchase. */
    private const EARNED = 160;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->withoutSeededCorrections();
        $this->fakeStripe();
    }

    // Merchant payouts

    public function test_overlapping_payout_sends_make_one_transfer(): void
    {
        $this->readyToPay();
        $this->stripe->beforeAnswer = fn () => $this->send();

        $payout = $this->payoutOf(1250);

        $this->assertSame(MerchantPayout::STATUS_SENT, $payout->status);
        $this->assertSame(0, $payout->attempts, 'Nothing was refused');
        $this->send();
        $this->send();
        $this->assertPaidOnce($payout);
    }

    public function test_a_late_error_never_undoes_a_payout_already_recorded(): void
    {
        $this->readyToPay();
        $this->stripe->loseAnswers = 1;
        $this->stripe->beforeAnswer = fn (array $transfer) => $this->postWebhook($this->stripeEvent('transfer.created', $transfer))->assertOk();

        $payout = $this->payoutOf(1250);

        $this->assertSame(MerchantPayout::STATUS_SENT, $payout->status);
        $this->assertPaidOnce($payout);
    }

    public function test_a_lost_payout_answer_is_looked_up_even_after_stripe_forgets_the_key(): void
    {
        $this->readyToPay();
        $this->stripe->loseAnswers = 1;
        $payout = $this->payoutOf(1250);
        $this->assertSame(MerchantPayout::STATUS_PENDING, $payout->status);

        $this->stripe->forgetKeys();
        $this->send();

        $this->assertPaidOnce($payout);
        $this->assertSame($this->stripe->transfers[0]['id'], $payout->fresh()->stripe_transfer_id);
    }

    public function test_a_row_marked_failed_is_looked_up_before_a_new_key_is_used(): void
    {
        $this->readyToPay();
        $this->stripe->loseAnswers = 1;
        $payout = $this->payoutOf(1250);
        // As an earlier version of the app could leave it: failed, though Stripe made the transfer.
        $payout->update(['status' => MerchantPayout::STATUS_FAILED, 'attempts' => 1]);

        $this->send();

        $this->assertPaidOnce($payout);
    }

    public function test_the_webhook_settles_a_payout_marked_failed(): void
    {
        $this->readyToPay();
        $this->stripe->loseAnswers = 1;
        $payout = $this->payoutOf(1250);
        $payout->update(['status' => MerchantPayout::STATUS_FAILED, 'attempts' => 1]);

        $this->postWebhook($this->stripeEvent('transfer.created', $this->stripe->transfers[0]))->assertOk();

        $this->assertPaidOnce($payout);
    }

    public function test_when_stripe_cant_be_looked_up_nothing_is_sent(): void
    {
        $this->readyToPay();
        $this->stripe->transferFailures = [['Could not reach Stripe.', false]];
        $payout = $this->payoutOf(1250);

        $this->stripe->lookupFailures = 1;
        $this->send();
        $this->assertSame(MerchantPayout::STATUS_PENDING, $payout->fresh()->status);
        $this->assertCount(1, $this->stripe->callsOf('transfer'), 'Only the first try');

        $this->send();
        $this->assertPaidOnce($payout);
        $this->assertCount(1, array_unique($this->stripe->idempotencyKeys), 'An unclear answer keeps its key');
    }

    public function test_a_payout_another_request_is_sending_is_left_alone_until_it_has_had_time(): void
    {
        $this->readyToPay();
        $this->stripe->transferFailures = [['Could not reach Stripe.', false]];
        $payout = $this->payoutOf(1250);
        // A request claimed it and has not heard back yet (or the server stopped mid-request).
        $payout->update(['failure_reason' => null]);
        $payout->touch();

        $this->assertSame(1, app(MerchantPayouts::class)->send($this->farragut())['waiting']);
        $this->assertCount(1, $this->stripe->callsOf('transfer'));

        $this->travel(6)->minutes();
        $this->send();
        $this->assertPaidOnce($payout);
    }

    // Sweeps

    public function test_overlapping_sweep_sends_make_one_transfer_and_the_money_never_comes_back(): void
    {
        $this->readyToSweep();
        $this->stripe->beforeAnswer = fn () => app(OperatingSweeps::class)->send(OperatingSweep::sole());

        $sweep = $this->sweep();

        $this->assertSame(OperatingSweep::STATUS_SENT, $sweep->status);
        $this->assertSame(-self::EARNED, (int) $sweep->ledgerEntries()->sum('amount_cents'), 'One sweep line, no returned line');
        $this->assertSame(0, app(OperatingSweeps::class)->sweepable());
        try {
            $this->sweep();
            $this->fail('The same money was swept twice.');
        } catch (InvalidArgumentException) {
        }
        $this->assertCount(1, $this->stripe->transfers);
        $this->assertSolvent();
    }

    public function test_a_lost_sweep_answer_is_looked_up_and_recorded_or_settled_by_the_webhook(): void
    {
        $this->readyToSweep();
        $this->stripe->loseAnswers = 1;
        $sweep = $this->sweep();
        $this->assertSame(OperatingSweep::STATUS_PENDING, $sweep->status);

        $this->stripe->forgetKeys();
        $this->assertSame(OperatingSweep::STATUS_SENT, app(OperatingSweeps::class)->send($sweep)->status);
        $this->assertCount(1, $this->stripe->transfers);
        $this->assertSolvent();
    }

    public function test_the_webhook_settles_a_pending_sweep(): void
    {
        $this->readyToSweep();
        $this->stripe->loseAnswers = 1;
        $sweep = $this->sweep();

        $this->postWebhook($this->stripeEvent('transfer.created', $this->stripe->transfers[0]))->assertOk();

        $this->assertSame([OperatingSweep::STATUS_SENT, null, $this->stripe->transfers[0]['id']], [$sweep->fresh()->status, $sweep->fresh()->open_key, $sweep->fresh()->stripe_transfer_id]);
        $this->assertSolvent();
    }

    public function test_a_refused_sweep_stays_reserved_until_stripe_can_be_looked_up(): void
    {
        $this->readyToSweep();
        $this->stripe->transferFailures = [['Stripe says the platform balance is too low for this transfer yet.', true]];
        $this->stripe->lookupFailures = 1;

        $sweep = $this->sweep();

        $this->assertSame(OperatingSweep::STATUS_PENDING, $sweep->status);
        $this->assertSame(-self::EARNED, (int) $sweep->ledgerEntries()->sum('amount_cents'), 'Nothing came back yet');
        $this->assertSame(OperatingSweep::STATUS_SENT, app(OperatingSweeps::class)->send($sweep)->status);
        $this->assertCount(1, $this->stripe->transfers);
        $this->assertSolvent();
    }

    // Corrections

    public function test_overlapping_card_refund_sends_make_one_refund(): void
    {
        $this->stripePurchase(20000, 'ch_test_R');
        $this->stripe->beforeAnswer = fn () => $this->retry(Correction::sole());

        $correction = $this->employerRefund();
        $this->retryQuietly($correction);

        $this->assertCount(1, $this->stripe->refunds);
        $this->postWebhook($this->stripeEvent('refund.created', $this->stripe->refunds[0]))->assertOk();
        $this->assertSame(Correction::STATUS_COMPLETED, $correction->fresh()->status);
        $this->assertLedgerInvariant();
        $this->assertSolvent();
    }

    public function test_overlapping_refund_reversals_pull_back_once(): void
    {
        $this->readyToPay();
        $payout = $this->payoutOf(1250);
        $this->stripe->beforeAnswer = fn () => $this->retry(Correction::sole());

        $correction = app(CorrectionDecisions::class)->approveRedemptionRefund($this->refundRequest($payout->redemption), $this->admin(), 'Refund part.', amountCents: 400);
        $this->retryQuietly($correction);

        $this->assertSame(400, $this->stripe->transfer($payout->stripe_transfer_id)['amount_reversed']);
        $this->postWebhook($this->reversedEvent($payout))->assertOk();
        $this->assertSame(Correction::STATUS_COMPLETED, $correction->fresh()->status);
        $this->assertLedgerInvariant();
        $this->assertSolvent();
    }

    public function test_a_lost_refund_answer_is_looked_up_even_after_stripe_forgets_the_key(): void
    {
        $this->stripePurchase(20000, 'ch_test_R');
        $this->stripe->loseAnswers = 1;
        $correction = $this->employerRefund();

        $this->stripe->forgetKeys();
        $this->retry($correction);

        $this->assertCount(1, $this->stripe->refunds);
        $this->assertSame($this->stripe->refunds[0]['id'], $correction->actions()->sole()->stripe_id);
    }

    public function test_a_failed_refund_that_stripe_did_make_cant_be_closed(): void
    {
        $this->stripePurchase(20000, 'ch_test_R');
        $this->stripe->loseAnswers = 1;
        $correction = $this->employerRefund();
        // As an earlier version of the app could leave it.
        $correction->actions()->sole()->update(['status' => CorrectionAction::STATUS_FAILED, 'attempts' => 1]);
        $correction->update(['status' => Correction::STATUS_FAILED]);
        $lines = CreditLedgerEntry::count();

        try {
            app(CorrectionDecisions::class)->close($correction, $this->admin(), 'Give up on it.');
            $this->fail('Credits were released for a refund Stripe made.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('did make this refund', $e->getMessage());
        }

        $this->assertSame($lines, CreditLedgerEntry::count());
        $this->postWebhook($this->stripeEvent('refund.created', $this->stripe->refunds[0]))->assertOk();
        $this->assertSame(Correction::STATUS_COMPLETED, $correction->fresh()->status);
        $this->assertSolvent();
    }

    public function test_a_refund_that_failed_later_is_retried_with_a_new_key_and_old_news_about_it_changes_nothing(): void
    {
        $this->stripePurchase(20000, 'ch_test_R');
        $correction = $this->employerRefund();
        $this->stripe->refunds[0]['status'] = 'failed';
        $this->postWebhook($this->stripeEvent('refund.failed', $this->stripe->refunds[0]))->assertOk();
        $this->assertSame(Correction::STATUS_FAILED, $correction->fresh()->status);

        $this->retry($correction->fresh());
        $this->assertCount(2, $this->stripe->refunds, 'The first one failed, so a second is right');
        $this->postWebhook($this->stripeEvent('refund.updated', $this->stripe->refunds[0]))->assertOk();
        $this->assertSame(Correction::STATUS_PROCESSING, $correction->fresh()->status);

        $this->postWebhook($this->stripeEvent('refund.created', $this->stripe->refunds[1]))->assertOk();
        $this->assertSame(Correction::STATUS_COMPLETED, $correction->fresh()->status);
        $this->assertSolvent();
    }

    private function readyToPay(): void
    {
        $this->stripePurchase();
        $this->onboard();
    }

    private function readyToSweep(): void
    {
        app(OperatingAccountSetup::class)->create('127.0.0.1');
        config(['payments.platform_fee_percent' => '2.5']);
        $this->stripePurchase(6400);
    }

    private function payoutOf(int $cents): MerchantPayout
    {
        return MerchantPayout::where('redemption_id', $this->cleared($cents)->id)->sole();
    }

    private function send(): void
    {
        app(MerchantPayouts::class)->send($this->farragut());
    }

    private function sweep(): OperatingSweep
    {
        return app(OperatingSweeps::class)->sweep($this->admin(), self::EARNED, 'Fees earned this week', self::EARNED);
    }

    private function employerRefund(): Correction
    {
        $employer = Employer::firstOrFail();
        $correction = Correction::create(['type' => Correction::TYPE_EMPLOYER_REFUND, 'status' => Correction::STATUS_REQUESTED,
            'open_key' => 'employer:'.$employer->id, 'requested_by_role' => Role::EmployerAdmin->value, 'reason_category' => 'other', 'employer_id' => $employer->id]);

        return app(CorrectionDecisions::class)->approveEmployerRefund($correction, $this->admin(), 'Refund.', 5000);
    }

    private function retry(Correction $correction): void
    {
        // Pressing Retry while the approval is still sending: the button's own path.
        $correction->refresh();
        if ($correction->status === Correction::STATUS_APPROVED) {
            app(CorrectionProcessor::class)->run($correction);

            return;
        }
        app(CorrectionDecisions::class)->retry($correction, $this->admin());
    }

    private function retryQuietly(Correction $correction): void
    {
        $this->retry($correction);
        $this->retry($correction);
    }

    private function assertPaidOnce(MerchantPayout $payout): void
    {
        $this->assertCount(1, $this->stripe->transfers);
        $this->assertSame(MerchantPayout::STATUS_SENT, $payout->fresh()->status);
        $this->assertSame(-$payout->amount_cents, (int) CreditLedgerEntry::where('merchant_payout_id', $payout->id)->sum('amount_cents'));
        $this->assertSolvent();
    }

    private function assertSolvent(): void
    {
        $now = app(SolvencyCheck::class)->now();
        $this->assertTrue($now->passes(), (string) $now->problem());
        $history = app(SolvencyCheck::class)->history();
        $this->assertTrue($history->passed(), $history->summary());
    }
}
