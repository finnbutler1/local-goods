<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Correction;
use App\Models\CreditLedgerEntry;
use App\Models\MerchantPayout;
use App\Models\OperatingSweep;
use App\Models\SolvencyCheckRun;
use App\Models\StripeChange;
use App\Models\StripeEvent;
use App\Models\StripeMovement;
use App\Services\Corrections\CorrectionDecisions;
use App\Services\Corrections\CorrectionLimits;
use App\Services\CreditLedger;
use App\Services\Payments\MerchantPayouts;
use App\Services\Payments\OperatingAccountSetup;
use App\Services\Payments\OperatingSweeps;
use App\Services\Payments\StripeReconciliation;
use App\Services\Payments\TransferReversals;
use App\Services\Solvency\SolvencyCheck;
use App\Support\StripeEnvironment;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SetsMerchantFee;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * Transfers and sweeps reversed in the Stripe Dashboard (ADR 0051 step 4):
 * exactly what came back is owed again, once per reversal, and the refunds
 * our own app makes never touch this path. Synthetic data, a fake Stripe.
 */
class TransferReversalsTest extends TestCase
{
    use MakesCorrections;
    use MakesStripeChanges;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use SetsMerchantFee;
    use UsesFakeStripe;

    private int $owedBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->withoutSeededCorrections();
        $this->fakeStripe();
    }

    // The two worked examples

    public function test_five_dollars_of_a_twelve_fifty_transfer(): void
    {
        $payout = $this->paidOut();

        $this->reverse($payout, 500);
        $this->send($payout)->assertJsonPath('outcome', 'transfer reversed: $5.00 of '.$payout->stripe_transfer_id.' owed again');

        $this->assertSame([['merchant_earned', 1250], ['payout', -1250], ['payout_reversed', 500]], $this->merchantLines($payout));
        $this->assertOwedAgain(500);
        $this->assertSame([MerchantPayout::STATUS_SENT, true], [$payout->fresh()->status, $payout->fresh()->wasReversedInStripe()]);
        $change = StripeChange::sole();
        $this->assertSame(['transfer_reversal', $payout->stripe_transfer_id, $payout->id, 500, 'recorded'],
            [$change->kind, $change->stripe_parent_id, $change->merchant_payout_id, $change->amount_cents, $change->state]);
        $this->assertSame([500, 'webhook'], [StripeMovement::sole()->amount_cents, StripeMovement::sole()->recorded_via]);
        $this->assertEverythingMatches();
    }

    public function test_a_four_dollar_app_refund_then_the_other_eight_fifty(): void
    {
        $payout = $this->paidOut();
        $this->appRefund($payout, 400);
        $this->send($payout)->assertJsonPath('outcome', fn ($o) => str_starts_with($o, 'refund recorded: '));
        $this->assertOwedAgain(0);

        $this->reverse($payout, 850);
        $this->send($payout)->assertJsonPath('outcome', fn ($o) => str_contains($o, 'refund already recorded') && str_ends_with($o, '$8.50 of '.$payout->stripe_transfer_id.' owed again'));

        $this->assertSame([['merchant_earned', 1250], ['payout', -1250], ['merchant_refunded', -400], ['refund_reversal', 400], ['payout_reversed', 850]], $this->merchantLines($payout));
        $this->assertOwedAgain(850);
        $this->assertSame(MerchantPayout::STATUS_REVERSED, $payout->fresh()->status, 'Nothing of it is with the merchant');
        $this->assertEverythingMatches();
    }

    // Once only, in any order

    public function test_repeated_late_and_out_of_order_events_book_each_reversal_once(): void
    {
        $payout = $this->paidOut();
        $this->reverse($payout, 500);
        $first = $this->reversedEvent($payout);
        $this->reverse($payout, 300);
        $second = $this->reversedEvent($payout);

        // The second event arrives first and shows both; the first is then old news.
        $this->postWebhook($second)->assertOk();
        $this->assertOwedAgain(800);
        $this->postWebhook($first)->assertOk()->assertJsonPath('outcome', fn ($o) => ! str_contains($o, 'owed again'));
        $this->postWebhook($first)->assertOk()->assertJsonPath('outcome', 'duplicate: already handled, nothing changed');
        $this->send($payout);

        $this->assertOwedAgain(800);
        $this->assertSame([2, 2, 2], [StripeChange::count(), StripeMovement::count(), $payout->reversalLines()->count()]);
        $this->assertEverythingMatches();
    }

    public function test_when_stripe_cannot_be_read_nothing_is_saved_and_the_same_event_works_later(): void
    {
        $payout = $this->paidOut();
        $this->reverse($payout, 500);
        $event = $this->reversedEvent($payout);
        $before = $this->moneyRows();
        $events = StripeEvent::count();

        $this->stripe->lookupFailures = 1;
        $this->postWebhook($event)->assertStatus(503);
        $this->assertSame([$before, $events], [$this->moneyRows(), StripeEvent::count()]);

        $this->postWebhook($event)->assertOk();
        $this->assertOwedAgain(500);

        // Handled already: answered without asking Stripe.
        $this->stripe->lookupFailures = 1;
        $this->postWebhook($event)->assertOk()->assertJsonPath('outcome', 'duplicate: already handled, nothing changed');
        $this->assertSame(1, $this->stripe->lookupFailures);
    }

    public function test_more_reversals_than_the_event_lists_are_all_booked(): void
    {
        $payout = $this->paidOut();
        for ($i = 0; $i < 12; $i++) {
            $this->reverse($payout, 100);
        }
        $event = $this->reversedEvent($payout);
        // Like Stripe: only the newest ten are in the event.
        $event['data']['object']['reversals']['data'] = array_slice($event['data']['object']['reversals']['data'], 0, 10);
        $event['data']['object']['reversals']['has_more'] = true;

        $this->postWebhook($event)->assertOk();

        $this->assertOwedAgain(1200);
        $this->assertEverythingMatches();
    }

    // Our own refunds never use this path

    public function test_app_refunds_never_ask_stripe_or_touch_the_new_tables(): void
    {
        $payout = $this->paidOut();

        foreach ([400, 850] as $n => $cents) {
            $this->appRefund($payout, $cents);
            $looked = count($this->stripe->callsOf('lookup'));
            $this->stripe->lookupFailures = 1;
            $this->send($payout)->assertJsonPath('outcome', fn ($o) => str_contains($o, 'refund recorded: ') && ! str_contains($o, 'owed again'));
            $this->send($payout)->assertJsonPath('outcome', fn ($o) => str_contains($o, 'refund already recorded') && ! str_contains($o, 'refund recorded: '));
            $this->stripe->lookupFailures = 0;
            $this->assertSame($looked, count($this->stripe->callsOf('lookup')), 'Stripe was not asked');
            $this->assertSame($n + 1, CreditLedgerEntry::where('merchant_payout_id', $payout->id)->where('type', 'refund_reversal')->count());
        }

        $this->assertOwedAgain(0);
        $this->assertSame([0, 0, 0], [StripeChange::count(), StripeMovement::count(), $payout->reversalLines()->count()]);
        $this->assertSame([MerchantPayout::STATUS_SENT, null], [$payout->fresh()->status, $payout->fresh()->reversed_at], 'As before: a refund leaves the payout sent');
        $this->assertEverythingMatches();
    }

    public function test_an_app_refund_and_a_dashboard_reversal_in_one_event_are_each_booked_once(): void
    {
        $payout = $this->paidOut();
        $correction = $this->appRefund($payout, 400);
        $this->reverse($payout, 300);

        // Neither event arrived until now.
        $this->send($payout)->assertJsonPath('outcome', fn ($o) => str_contains($o, 'refund recorded: ') && str_contains($o, '$3.00 of '));
        $this->send($payout);

        $this->assertSame(Correction::STATUS_COMPLETED, $correction->fresh()->status);
        $this->assertSame([['merchant_earned', 1250], ['payout', -1250], ['merchant_refunded', -400], ['refund_reversal', 400], ['payout_reversed', 300]], $this->merchantLines($payout));
        $this->assertOwedAgain(300);
        $this->assertEverythingMatches();
    }

    public function test_an_app_refund_confirmed_after_the_dashboard_reversal_is_still_booked_as_a_refund(): void
    {
        $payout = $this->paidOut();
        $this->appRefund($payout, 400);
        $stale = $this->reversedEvent($payout);
        $this->reverse($payout, 850);
        $event = $this->reversedEvent($payout);
        // The Dashboard's reversal is news on its own: Stripe is read, and our refund found there is left for its own path.
        $event['data']['object']['reversals']['data'] = array_slice($event['data']['object']['reversals']['data'], 0, 1);

        $this->postWebhook($event)->assertOk()->assertJsonPath('outcome', 'transfer reversed: $8.50 of '.$payout->stripe_transfer_id.' owed again');
        $this->postWebhook($stale)->assertOk()->assertJsonPath('outcome', fn ($o) => str_starts_with($o, 'refund recorded: '));

        $this->assertOwedAgain(850);
        $this->assertSame(1, StripeChange::count());
        $this->assertEverythingMatches();
    }

    public function test_with_a_merchant_fee_only_what_left_the_merchant_is_owed_again(): void
    {
        $this->setMerchantFee(200, 10);
        $payout = $this->paidOut(1000);
        $this->assertSame(970, $payout->amount_cents);

        $this->reverse($payout, 970);
        $this->send($payout);

        $this->assertOwedAgain(970);
        $this->assertSame(MerchantPayout::STATUS_REVERSED, $payout->fresh()->status);
        $this->assertEverythingMatches();
    }

    // What a partly reversed payout can and can't do

    public function test_reversed_money_is_never_sent_again_paid_as_simulated_or_refunded(): void
    {
        $payout = $this->paidOut();
        $this->reverse($payout, 500);
        $this->send($payout);
        $shop = $this->farragut();
        $transfers = count($this->stripe->transfers);

        app(MerchantPayouts::class)->send($shop);
        $this->assertCount($transfers, $this->stripe->transfers);

        $this->assertSame($shop->payableCents() - 500, $shop->owedSimulatedCents());
        try {
            app(CreditLedger::class)->payout($shop, $shop->payableCents(), MerchantPayout::STATUS_SIMULATED);
            $this->fail('Stripe money was paid out as simulated.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('owed through Stripe test mode', $e->getMessage());
        }

        $this->assertSame('blocked', CorrectionLimits::refundPath($payout->redemption->fresh())['path']);
        try {
            $this->appRefund($payout, 100);
            $this->fail('Refunded a transfer someone reversed.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(CorrectionDecisions::REVERSED_IN_DASHBOARD, $e->getMessage());
        }
        $adjustment = Correction::create(['type' => Correction::TYPE_MERCHANT_ADJUSTMENT, 'status' => Correction::STATUS_REQUESTED, 'open_key' => 'payout:'.$payout->id,
            'requested_by_role' => 'merchant', 'reason_category' => 'not_paid', 'merchant_id' => $shop->id, 'merchant_payout_id' => $payout->id]);
        try {
            app(CorrectionDecisions::class)->approveMerchantAdjustment($adjustment, $this->admin(), 'Looks owed.');
            $this->fail('Sent again.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(CorrectionDecisions::REVERSED_IN_DASHBOARD, $e->getMessage());
        }
    }

    public function test_the_shop_and_the_admins_see_the_amount_owed_again(): void
    {
        $payout = $this->paidOut();
        $this->reverse($payout, 500);
        $this->send($payout);

        $this->assertContains('$5.00 owed to Farragut Grind through Stripe is not sent yet (reversed in Stripe; a person decides what happens next).', app(StripeReconciliation::class)->report()['notes']);
        $this->assertContains('transferred '.$payout->stripe_transfer_id.', $5.00 of it reversed in Stripe, owed again', $payout->redemption->fresh()->auditTrail());
        $this->signIn(Role::Merchant);
        $this->get(route('merchant.dashboard'))->assertOk()
            ->assertSee('$5.00 of this was reversed in Stripe, so you are owed it again.');
        $this->signIn(Role::BidAdmin);
        $this->get(route('bid-admin.participation'))->assertOk()->assertSeeInOrder(['Farragut Grind', '$5.00']);
    }

    // Before its transfer is recorded, and a transfer that isn't the recorded one

    public function test_a_partial_reversal_that_arrives_first_records_the_transfer_then_the_part(): void
    {
        $this->stripe->loseAnswers = 1;
        $payout = $this->paidOut(expect: MerchantPayout::STATUS_PENDING);
        $transfer = $this->stripe->transfers[0];
        $this->stripe->reverseTransfer($transfer['id'], ['amount' => 500], 'fake-early');

        $this->postWebhook($this->stripeEvent('transfer.reversed', $this->stripe->transfer($transfer['id'])))->assertOk();
        $this->postWebhook($this->stripeEvent('transfer.created', $transfer))->assertOk()->assertJsonPath('outcome', 'transfer already recorded: '.$transfer['id']);

        $this->assertSame([MerchantPayout::STATUS_SENT, $transfer['id']], [$payout->fresh()->status, $payout->fresh()->stripe_transfer_id]);
        $this->assertSame([['merchant_earned', 1250], ['payout', -1250], ['payout_reversed', 500]], $this->merchantLines($payout));
        $this->assertEverythingMatches();
    }

    public function test_reversing_a_second_transfer_never_makes_the_real_one_owed_again(): void
    {
        $payout = $this->paidOut();
        $extra = ['id' => 'tr_test_extra'] + $this->stripe->transfers[0];
        $this->stripe->transfers[] = $extra;
        $lines = CreditLedgerEntry::count();
        $this->stripe->reverseTransfer('tr_test_extra', ['amount' => 1250], 'fake-extra');

        // Its reversal arrives before its transfer.created.
        $this->postWebhook($this->stripeEvent('transfer.reversed', $this->stripe->transfer('tr_test_extra')))->assertOk()->assertJsonPath('outcome', 'double transfer reversed: tr_test_extra');
        $this->postWebhook($this->stripeEvent('transfer.created', $extra))->assertOk();

        $this->assertSame([$lines, 0], [CreditLedgerEntry::count(), StripeChange::count()]);
        $this->assertSame(MerchantPayout::STATUS_SENT, $payout->fresh()->status);
        $this->assertEverythingMatches();
    }

    // Sweeps

    public function test_a_partly_reversed_sweep_is_back_by_that_amount_and_can_be_swept_again(): void
    {
        $sweep = $this->sweptFees();
        $sweeps = app(OperatingSweeps::class);
        $this->assertSame(0, $sweeps->sweepable());

        $this->stripe->reverseTransfer($sweep->stripe_transfer_id, ['amount' => 60], 'fake-sweep-back');
        $event = $this->stripeEvent('transfer.reversed', $this->stripe->transfer($sweep->stripe_transfer_id));
        $this->postWebhook($event)->assertOk()->assertJsonPath('outcome', 'sweep reversed: $0.60 of '.$sweep->stripe_transfer_id.' back with the unswept fees');
        $this->postWebhook(['id' => 'evt_test_again'] + $event)->assertOk();

        $this->assertSame(60, $sweeps->sweepable());
        $this->assertSame([-160, 60], CreditLedgerEntry::where('operating_sweep_id', $sweep->id)->orderBy('id')->pluck('amount_cents')->all());
        $this->assertEverythingMatches();
        $this->actingAs($this->admin())->get(route('money'))->assertOk()->assertSee('$0.60 of it was reversed in Stripe');

        $this->assertSame(OperatingSweep::STATUS_SENT, $sweeps->sweep($this->admin(), 60, 'Swept again', 60)->status);
        $this->assertSame(0, $sweeps->sweepable());
        $this->assertEverythingMatches();
    }

    public function test_a_sweep_reversed_before_its_answer_arrives_is_recorded_and_put_back(): void
    {
        $sweep = $this->sweptFees(loseAnswer: true);
        $this->assertSame(OperatingSweep::STATUS_PENDING, $sweep->status);
        $transfer = $this->stripe->transfers[0];
        $this->stripe->reverseTransfer($transfer['id'], ['amount' => 160], 'fake-sweep-early');

        $this->postWebhook($this->stripeEvent('transfer.reversed', $this->stripe->transfer($transfer['id'])))->assertOk();

        $this->assertSame([OperatingSweep::STATUS_SENT, $transfer['id']], [$sweep->fresh()->status, $sweep->fresh()->stripe_transfer_id]);
        $this->assertSame(160, app(OperatingSweeps::class)->sweepable());
        $this->assertEverythingMatches();
    }

    // Anything uncertain is flagged, never guessed

    public function test_a_reversal_that_does_not_add_up_is_flagged_and_not_booked(): void
    {
        $payout = $this->paidOut();
        $this->reverse($payout, 500);
        $lines = CreditLedgerEntry::count();
        $real = $this->stripe->transfers[0]['reversals']['data'][0];

        foreach ([TransferReversals::NO_MOVEMENT => ['balance_transaction' => null], TransferReversals::NOT_USD => ['currency' => 'cad'],
            TransferReversals::MORE_THAN_SENT => ['amount' => 1251]] as $why => $odd) {
            $this->stripe->transfers[0]['reversals']['data'][0] = $odd + $real;
            $this->send($payout)->assertJsonPath('outcome', 'flagged, not recorded: reversal '.$real['id'].' ('.$why.')');
            $this->assertSame(['flagged', $why], [StripeChange::sole()->state, StripeChange::sole()->reason]);
        }
        $this->assertSame([$lines, 0], [CreditLedgerEntry::count(), StripeMovement::count()]);
        $this->assertFalse((bool) SolvencyCheckRun::latest('id')->first()->passed, 'Shown on Where the money is at once');

        // Once Stripe's answer adds up, the same row is booked.
        $this->stripe->transfers[0]['reversals']['data'][0] = $real;
        $this->send($payout);
        $this->assertSame(['recorded', null], [StripeChange::sole()->state, StripeChange::sole()->reason]);
        $this->assertOwedAgain(500);
        $this->assertEverythingMatches();
    }

    // What the code before ADR 0051 booked

    public function test_a_whole_transfer_the_old_code_booked_right_is_left_alone(): void
    {
        $payout = $this->paidOut();
        $this->reverse($payout, 1250);
        $this->bookedByTheOldCode($payout);
        $before = $this->moneyRows();

        $this->send($payout)->assertJsonPath('outcome', fn ($o) => str_starts_with($o, 'reversal already recorded'));

        $this->assertSame($before, $this->moneyRows());
        $this->assertOwedAgain(1250);
        $this->assertEverythingMatches();
        $this->artisan('stripe:check-reversals')->expectsOutputToContain('Every reversal is in the ledger at the amount Stripe shows.')->assertExitCode(0);
    }

    public function test_a_wrong_amount_the_old_code_booked_is_found_and_only_reported(): void
    {
        $payout = $this->paidOut();
        $this->reverse($payout, 500);
        $this->bookedByTheOldCode($payout);
        $before = $this->moneyRows();
        $calls = count($this->stripe->calls);

        $this->artisan('stripe:check-reversals')
            ->expectsOutputToContain('Payout #'.$payout->id.' to Farragut Grind, reversed in the Dashboard ('.$payout->stripe_transfer_id.'): Stripe $5.00, ledger $12.50.')
            ->expectsOutputToContain('Proposed, NOT made: One new ledger line, payout_reversed, of -$7.50 on Farragut Grind\'s account. No existing line changes.')
            ->assertExitCode(1);
        $this->assertSame($before, $this->moneyRows(), 'It wrote nothing');
        $this->assertSame(['lookup'], array_values(array_unique(array_column(array_slice($this->stripe->calls, $calls), 0))), 'It only read from Stripe');

        // A later event doesn't add to the wrong line; it is flagged.
        $this->send($payout)->assertJsonPath('outcome', fn ($o) => str_contains($o, TransferReversals::BOOKED_BEFORE));
        $this->assertOwedAgain(1250);
        $this->assertNotEmpty(array_filter(app(SolvencyCheck::class)->recordsAgree(), fn ($m) => str_contains($m, 'could not be booked')));
    }

    public function test_the_old_mistake_after_an_app_refund_is_found_too(): void
    {
        $payout = $this->paidOut();
        $this->appRefund($payout, 400);
        $this->send($payout);
        $this->reverse($payout, 850);
        $this->bookedByTheOldCode($payout);

        $this->artisan('stripe:check-reversals')->expectsOutputToContain('Stripe $8.50, ledger $12.50.')->expectsOutputToContain('payout_reversed, of -$4.00')->assertExitCode(1);
        $this->assertContains('Payout #'.$payout->id.' was $12.50, but the ledger says $16.50 of it came back.', app(SolvencyCheck::class)->recordsAgree(), 'The full solvency check sees it without Stripe');
    }

    public function test_the_check_finds_a_reversal_that_was_never_booked_and_says_when_it_could_not_look(): void
    {
        $payout = $this->paidOut();
        $this->artisan('stripe:check-reversals')->expectsOutputToContain('Checked 1 transfers and sweeps; 0 had money reversed.')->assertExitCode(0);

        $this->reverse($payout, 500);
        $this->artisan('stripe:check-reversals')->expectsOutputToContain('Stripe $5.00, ledger $0.00.')->assertExitCode(1);

        $this->stripe->lookupFailures = 1;
        $this->artisan('stripe:check-reversals')->expectsOutputToContain('this was not checked')->assertExitCode(2);
        config(['services.stripe.secret' => null]);
        $this->artisan('stripe:check-reversals')->expectsOutputToContain('Nothing was checked')->assertExitCode(2);
    }

    // Set-up

    private function paidOut(int $cents = 1250, string $expect = MerchantPayout::STATUS_SENT): MerchantPayout
    {
        $purchase = $this->stripePurchase(50000);
        $purchase->forceFill(['payment_token' => 'fake-token-1'])->save();
        $this->stripe->paymentIntents[] = ['id' => $purchase->stripe_payment_intent_id, 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 50000,
            'amount_received' => 50000, 'currency' => 'usd', 'metadata' => ['lg_purchase_token' => 'fake-token-1'] + StripeEnvironment::tag()];
        $this->onboard();
        $this->owedBefore = $this->farragut()->payableCents();
        $payout = MerchantPayout::where('redemption_id', $this->cleared($cents)->id)->sole();
        $this->assertSame($expect, $payout->status);

        return $payout;
    }

    private function sweptFees(bool $loseAnswer = false): OperatingSweep
    {
        config(['payments.platform_fee_percent' => '2.5']);
        app(OperatingAccountSetup::class)->create('127.0.0.1');
        $purchase = $this->stripePurchase(6400);
        $purchase->forceFill(['payment_token' => 'fake-token-2'])->save();
        $this->stripe->paymentIntents[] = ['id' => $purchase->stripe_payment_intent_id, 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 6560,
            'amount_received' => 6560, 'currency' => 'usd', 'metadata' => ['lg_purchase_token' => 'fake-token-2'] + StripeEnvironment::tag()];

        $this->stripe->loseAnswers = $loseAnswer ? 1 : 0;

        return app(OperatingSweeps::class)->sweep($this->admin(), 160, 'Fees earned this week', 160);
    }

    private function reverse(MerchantPayout $payout, int $cents): void
    {
        $this->stripe->reverseTransfer($payout->stripe_transfer_id, ['amount' => $cents], 'fake-dashboard-'.bin2hex(random_bytes(4)));
    }

    private function send(MerchantPayout $payout): TestResponse
    {
        return $this->postWebhook($this->reversedEvent($payout))->assertOk();
    }

    private function appRefund(MerchantPayout $payout, int $cents): Correction
    {
        return app(CorrectionDecisions::class)->approveRedemptionRefund($this->refundRequest($payout->redemption), $this->admin(), 'Refund.', amountCents: $cents);
    }

    /** Exactly what recordStripeReversal wrote before ADR 0051. */
    private function bookedByTheOldCode(MerchantPayout $payout): void
    {
        $payout->update(['status' => MerchantPayout::STATUS_REVERSED, 'reversed_at' => now(), 'failure_reason' => 'Reversed in Stripe. Owed again; a person decides what happens next.']);
        CreditLedgerEntry::create(['merchant_id' => $payout->merchant_id, 'amount_cents' => $payout->amount_cents, 'type' => 'payout_reversed',
            'merchant_payout_id' => $payout->id, 'description' => 'Stripe test-mode transfer '.$payout->stripe_transfer_id.' reversed; owed again', 'created_at' => now()]);
    }

    /** @return list<array{0: string, 1: int}> the merchant's lines for this sale, in order */
    private function merchantLines(MerchantPayout $payout): array
    {
        return DB::table('credit_ledger_entries')->where('merchant_id', $payout->merchant_id)
            ->where(fn ($q) => $q->where('merchant_payout_id', $payout->id)->orWhere('redemption_id', $payout->redemption_id))
            ->orderBy('id')->get()->map(fn ($l) => [$l->type, (int) $l->amount_cents])->all();
    }

    private function assertOwedAgain(int $cents): void
    {
        $this->assertSame([$cents, $cents], [$this->farragut()->payableCents() - $this->owedBefore, $this->farragut()->owedViaStripeCents()]);
    }

    /** The ledger invariant, solvency now and at every past moment, and reconciliation. */
    private function assertEverythingMatches(): void
    {
        // The shared invariant doesn't know sweeps; solvency covers those.
        if (OperatingSweep::doesntExist()) {
            $this->assertLedgerInvariant();
        }
        $check = app(SolvencyCheck::class);
        $this->assertTrue($check->now()->passes(), (string) $check->now()->problem());
        $history = $check->history();
        $this->assertTrue($history->passed(), $history->summary().' '.implode(' ', $history->mismatches));
        $this->assertSame([], app(StripeReconciliation::class)->report()['mismatches']);
    }
}
