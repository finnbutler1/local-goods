<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Correction;
use App\Models\CorrectionAction;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Models\StripeChange;
use App\Models\StripeEvent;
use App\Services\Corrections\CorrectionDecisions;
use App\Services\Payments\StripeReconciliation;
use App\Services\Solvency\SolvencyCheck;
use App\Support\StripeEnvironment;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * A card refund the app made that succeeds and fails later: the bank sent
 * the money back (ADR 0051). Its credits are still held, so a platform admin
 * must be able to retry it or close it, and nothing is ever counted twice.
 */
class AppRefundFailsLateTest extends TestCase
{
    use MakesCorrections;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use UsesFakeStripe;

    private Employer $employer;

    private CreditPurchase $purchase;

    private int $bought;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->withoutSeededCorrections();
        $this->fakeStripe();
        $this->employer = Employer::orderBy('id')->firstOrFail();
        $this->purchase = $this->paidInStripe('ch_test_A');
        $this->bought = $this->employer->balanceCents();
    }

    public function test_closing_gives_the_held_credits_back(): void
    {
        $correction = $this->refundedThenFailed(4000);

        $this->assertSame([Correction::STATUS_FAILED, 'employer:'.$this->employer->id, null], [$correction->status, $correction->open_key, $correction->completed_at]);
        $this->assertStringContainsString('retry or close', $correction->failure_reason);
        $this->assertSame($this->bought - 4000, $this->employer->balanceCents(), 'Still held');
        $this->assertBooksMatch(refunded: 0);

        app(CorrectionDecisions::class)->close($correction, $this->admin(), 'The card refused it.');

        $this->assertSame([$this->bought, Correction::STATUS_CLOSED], [$this->employer->balanceCents(), $correction->fresh()->status]);
        $this->assertSame(['employer_refund_hold -4000', 'employer_refunded 0', 'employer_refund_returned 0', 'employer_refund_released 4000'], $this->lines($correction));
        $this->assertSame(10000, $this->purchase->fresh()->refundableCents());
        $this->assertBooksMatch(refunded: 0);
    }

    public function test_a_retry_that_works_a_retry_stripe_refuses_and_one_that_fails_late_again(): void
    {
        $correction = $this->refundedThenFailed(4000);
        $decisions = app(CorrectionDecisions::class);

        // Stripe refused a second refund to the same card in the trial.
        $this->stripe->refundFailures = [['This card cannot be refunded.', true]];
        $this->assertSame(Correction::STATUS_FAILED, $decisions->retry($correction, $this->admin())->status);
        $this->assertAudited(AuditAction::CorrectionRetried, $this->admin(), $correction);
        $this->assertBooksMatch(refunded: 0);

        $decisions->retry($correction->fresh(), $this->admin());
        $this->news('refund.created', 1);
        $this->assertSame(Correction::STATUS_COMPLETED, $correction->fresh()->status);
        $this->assertBooksMatch(refunded: 4000);

        $this->failsLate(1);
        $this->assertSame(Correction::STATUS_FAILED, $correction->fresh()->status);
        $this->assertBooksMatch(refunded: 0);
        $decisions->retry($correction->fresh(), $this->admin());
        $this->news('refund.created', 2);

        $this->assertSame(['employer_refund_hold -4000', 'employer_refunded 0', 'employer_refund_returned 0', 'employer_refunded 0', 'employer_refund_returned 0', 'employer_refunded 0'], $this->lines($correction));
        $this->assertSame($this->bought - 4000, $this->employer->balanceCents());
        $this->assertBooksMatch(refunded: 4000);
    }

    public function test_repeated_and_late_news_changes_nothing(): void
    {
        $correction = $this->refundedThenFailed(4000);
        $old = ['status' => 'succeeded'] + $this->stripe->refunds[0];
        $lines = $this->lines($correction);

        // "It succeeded" and "it is pending" from before the failure, delivered only now, and the failure again.
        foreach ([['refund.updated', $old, 'card refund failure already recorded: '.$old['id']], ['refund.updated', ['status' => 'pending'] + $old, 'card refund failure already recorded: '.$old['id']],
            ['refund.failed', $this->stripe->refunds[0], 'card refund failure already recorded: '.$old['id']]] as [$type, $refund, $outcome]) {
            $this->postWebhook($this->stripeEvent($type, $refund))->assertOk()->assertJsonPath('outcome', $outcome);
        }
        $this->assertSame([$lines, Correction::STATUS_FAILED], [$this->lines($correction), $correction->fresh()->status]);

        // The same old news while a newer attempt is on its way, and after it is done.
        app(CorrectionDecisions::class)->retry($correction->fresh(), $this->admin());
        $this->postWebhook($this->stripeEvent('refund.updated', $old))->assertOk()->assertJsonPath('outcome', 'ignored: an earlier attempt, failed: '.$old['id']);
        $this->assertSame([$lines, Correction::STATUS_PROCESSING], [$this->lines($correction), $correction->fresh()->status]);
        $this->news('refund.created', 1);
        $this->postWebhook($this->stripeEvent('refund.updated', $old))->assertOk();
        $this->postWebhook($this->stripeEvent('refund.failed', $this->stripe->refunds[0]))->assertOk();

        $this->assertSame([Correction::STATUS_COMPLETED, 0], [$correction->fresh()->status, StripeChange::count()]);
        $this->assertBooksMatch(refunded: 4000);
    }

    public function test_when_stripe_cannot_be_read_the_news_waits(): void
    {
        $correction = $this->refundedThenFailed(4000);
        $events = StripeEvent::count();
        $this->stripe->lookupFailures = 1;

        $this->postWebhook($this->stripeEvent('refund.updated', ['status' => 'succeeded'] + $this->stripe->refunds[0]))->assertStatus(503);

        $this->assertSame([$events, Correction::STATUS_FAILED], [StripeEvent::count(), $correction->fresh()->status]);
    }

    public function test_it_reopens_even_when_the_employer_has_asked_for_another_refund_since(): void
    {
        $first = $this->approved(4000);
        $this->news('refund.created', 0);
        $newer = $this->request();

        $this->failsLate(0);

        $this->assertSame([Correction::STATUS_FAILED, null], [$first->fresh()->status, $first->fresh()->open_key]);
        $this->assertSame([Correction::STATUS_REQUESTED, 'employer:'.$this->employer->id], [$newer->fresh()->status, $newer->fresh()->open_key]);
        app(CorrectionDecisions::class)->close($first->fresh(), $this->admin(), 'The card refused it.');
        $this->assertSame(Correction::STATUS_PROCESSING, app(CorrectionDecisions::class)->approveEmployerRefund($newer, $this->admin(), 'Refund.', 1000)->status);
    }

    /** Split over two payments, one refused, the rest closed: a late failure of the part that worked returns only that part. */
    public function test_a_part_that_fails_after_the_rest_was_closed_gives_its_credits_straight_back(): void
    {
        $this->paidInStripe('ch_test_B');
        $start = $this->employer->balanceCents();
        $this->stripe->refundFailures = [['Refused.', true]];
        $correction = $this->approved(15000);
        $this->assertSame([5000], array_column($this->stripe->refunds, 'amount'), 'The $100.00 part was refused');
        $this->news('refund.created', 0);
        app(CorrectionDecisions::class)->close($correction->fresh(), $this->admin(), 'Closing the rest.');
        $this->assertSame($start - 5000, $this->employer->balanceCents());

        $this->failsLate(0);

        $this->assertSame([$start, Correction::STATUS_CLOSED], [$this->employer->balanceCents(), $correction->fresh()->status]);
        $this->assertBooksMatch(refunded: 0);
    }

    /** A late failure from before this was recorded: an action marked failed, with no line saying the money came back. */
    public function test_history_still_adds_up_for_one_from_before(): void
    {
        $correction = $this->approved(4000);
        $this->news('refund.created', 0);
        CorrectionAction::where('correction_id', $correction->id)->update(['status' => CorrectionAction::STATUS_FAILED]);

        $this->assertBooksMatch(refunded: 0, reconciles: false);
    }

    // stripe:check-app-refunds

    public function test_it_finds_refunds_that_failed_after_they_completed_and_writes_nothing(): void
    {
        $correction = $this->approved(4000);
        $rows = fn () => [CorrectionAction::orderBy('id')->get()->toArray(), Correction::orderBy('id')->get()->toArray(), CreditLedgerEntry::count(), StripeEvent::count()];
        $check = function (int $exit, string ...$says) use ($rows) {
            [$before, $refunds] = [$rows(), $this->stripe->refunds];
            $run = $this->artisan('stripe:check-app-refunds')->expectsOutputToContain('Checked 1 card refunds the app sent.')->expectsOutputToContain('Read-only: nothing was changed.');
            foreach ($says as $line) {
                $run->expectsOutputToContain($line);
            }
            $run->assertExitCode($exit)->run();
            $this->assertSame([$before, $refunds], [$rows(), $this->stripe->refunds]);
        };

        $check(1, 'Stripe refunded it, and we still show it as not finished.');
        $this->news('refund.created', 0);
        $check(0, 'None is stuck.');

        // Stripe says it failed, and nobody told us.
        $this->stripe->refunds[0]['status'] = 'failed';
        $check(1, 'It failed in Stripe, and we still show it as refunded.');

        // What the code before ADR 0051 left when it was told: the step failed, the request completed, no line.
        CorrectionAction::where('correction_id', $correction->id)->update(['status' => CorrectionAction::STATUS_FAILED]);
        $this->assertSame(Correction::STATUS_COMPLETED, $correction->fresh()->status);
        $check(1, 'Request #'.$correction->id.', '.$this->purchase->reference, 'It failed in Stripe after it had gone through, and the request still says completed.', '1 stuck.');

        $this->stripe->lookupFailures = 1;
        $this->artisan('stripe:check-app-refunds')->expectsOutputToContain('so this was not checked')->assertExitCode(2);
    }

    /** One that failed late since then is open for a person already, so it isn't stuck. */
    public function test_a_late_failure_recorded_properly_is_not_stuck(): void
    {
        $this->refundedThenFailed(4000);

        $this->artisan('stripe:check-app-refunds')->expectsOutputToContain('None is stuck.')->assertExitCode(0);
    }

    /** $100.00 of credits, with its payment in the fake Stripe, so reconciliation can compare them. */
    private function paidInStripe(string $charge): CreditPurchase
    {
        $purchase = $this->stripePurchase(10000, $charge);
        $this->stripe->paymentIntents[] = ['id' => $purchase->stripe_payment_intent_id, 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 10000,
            'amount_received' => 10000, 'currency' => 'usd', 'latest_charge' => $charge, 'metadata' => ['lg_purchase_token' => 'fake-token'] + StripeEnvironment::tag()];

        return $purchase;
    }

    private function request(): Correction
    {
        return Correction::create(['type' => Correction::TYPE_EMPLOYER_REFUND, 'status' => Correction::STATUS_REQUESTED, 'open_key' => 'employer:'.$this->employer->id,
            'requested_by_role' => Role::EmployerAdmin->value, 'reason_category' => 'other', 'employer_id' => $this->employer->id]);
    }

    private function approved(int $cents): Correction
    {
        return app(CorrectionDecisions::class)->approveEmployerRefund($this->request(), $this->admin(), 'Refund.', $cents);
    }

    private function news(string $type, int $refund): void
    {
        $this->travel(1)->minutes();
        $this->postWebhook($this->stripeEvent($type, $this->stripe->refunds[$refund], now()->getTimestamp()))->assertOk();
    }

    private function failsLate(int $refund): void
    {
        $this->stripe->refunds[$refund]['status'] = 'failed';
        $this->news('refund.failed', $refund);
    }

    private function refundedThenFailed(int $cents): Correction
    {
        $correction = $this->approved($cents);
        $this->news('refund.created', 0);
        $this->assertSame(Correction::STATUS_COMPLETED, $correction->fresh()->status);
        $this->failsLate(0);

        return $correction->fresh();
    }

    /** @return list<string> */
    private function lines(Correction $correction): array
    {
        return CreditLedgerEntry::where('correction_id', $correction->id)->orderBy('id')->get()->map(fn ($l) => $l->type.' '.$l->amount_cents)->all();
    }

    private function assertBooksMatch(int $refunded, bool $reconciles = true): void
    {
        $check = app(SolvencyCheck::class);
        $history = $check->history();
        $this->assertTrue($history->passed(), $history->summary());
        $this->assertSame([$refunded, $refunded], [$check->now()->refundedCents, $history->final->refundedCents]);
        $this->assertSame($check->now()->toArray(), $history->final->toArray());
        $this->assertLedgerInvariant();
        if ($reconciles) {
            $this->assertSame([], app(StripeReconciliation::class)->report()['mismatches']);
        }
    }
}
