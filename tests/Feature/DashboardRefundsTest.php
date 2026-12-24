<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Enums\Role;
use App\Models\BidProgramFeePayment;
use App\Models\Correction;
use App\Models\CorrectionAction;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\SolvencyCheckRun;
use App\Models\StripeChange;
use App\Models\StripeEvent;
use App\Models\StripeMovement;
use App\Models\StripeShortfallSettlement;
use App\Services\Corrections\CorrectionDecisions;
use App\Services\CreditLedger;
use App\Services\Payments\DashboardRefunds;
use App\Services\Payments\OperatingAccountSetup;
use App\Services\Payments\OperatingSweeps;
use App\Services\Payments\ShortfallSettlements;
use App\Services\Payments\StripeReconciliation;
use App\Services\Solvency\SolvencyCheck;
use App\Support\StripeEnvironment;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use LogicException;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * Card payments refunded in the Stripe Dashboard, and the shortfalls they can
 * leave (ADR 0051 step 5). Synthetic data, a fake Stripe.
 */
class DashboardRefundsTest extends TestCase
{
    use MakesCorrections;
    use MakesDashboardRefunds;
    use MakesStripeChanges;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use UsesFakeStripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->withoutSeededCorrections();
        $this->fakeStripe();
        $this->onboard();
        $this->newEmployer();
    }

    // Finn's worked examples, line by line

    private const EXAMPLE_B = [
        'employer purchase +100.00',
        'employer allocation_out -70.00', 'employee allowance +70.00',
        'employee redemption -50.00', 'merchant merchant_earned +50.00', 'merchant payout -50.00',
        'employer stripe_credits_taken -30.00',
    ];

    public function test_example_a_nothing_given_out_and_forty_dollars_refunded(): void
    {
        $refund = $this->dashboardRefund($this->buy(10000), 4000);

        $this->assertSame('dashboard refund recorded: '.$refund.' $40.00', $this->tell($refund));

        $this->assertSame(['employer purchase +100.00', 'employer stripe_credits_taken -40.00'], $this->allLines());
        $this->assertSame([6000, 0], [$this->acme->balanceCents(), $this->openCents()]);
        $this->assertSame([-4000, 'refund', 'webhook'], [StripeMovement::sole()->amount_cents, StripeMovement::sole()->type, StripeMovement::sole()->recorded_via]);
        $this->assertLedgerInvariant();
        $this->assertEverythingMatches();
    }

    public function test_example_b_seventy_given_fifty_spent_and_all_of_it_refunded(): void
    {
        $refund = $this->exampleB();

        $this->assertSame(self::EXAMPLE_B, $this->allLines());
        $this->assertSame([0, 2000, 7000], [$this->acme->balanceCents(), $this->employee()->balanceCents(), $this->openCents()]);
        $this->assertSame('dashboard refund already recorded: '.$refund, $this->tell($refund, 'refund.updated'));
        $this->assertLedgerInvariant();
        $this->assertShortBy(7000);
        $run = SolvencyCheckRun::latest();
        $this->assertSame([false, 'stripe'], [$run->passed, $run->trigger], 'Shown on Where the Money Is at once');
        $this->assertStringContainsString('short by $70.00', $run->failures['windows'][0]['problem']);
    }

    public function test_example_c_settled_with_collect(): void
    {
        $refund = $this->exampleB();
        $this->buy(10000);
        $this->assertShortBy(7000);

        $settled = $this->settle($refund, 'collect', 7000);

        $this->assertSame([...self::EXAMPLE_B, 'employer purchase +100.00', 'employer shortfall_collected -70.00'], $this->allLines());
        $this->assertSame([3000, 2000, 0], [$this->acme->balanceCents(), $this->employee()->balanceCents(), $this->openCents()]);
        $this->assertSame(['collect', 7000, $this->admin()->id], [$settled->method, $settled->amount_cents, $settled->decided_by_user_id]);
        $this->assertLedgerInvariant();
        $this->assertSettledIsSaid();
    }

    public function test_example_c_settled_with_cover(): void
    {
        $refund = $this->exampleB();
        $this->feesEarned();
        $this->firstLine = CreditLedgerEntry::where('type', 'stripe_credits_taken')->sole()->id;
        $lineOfFee = 'local goods bid_program_fee +5000.00';

        $this->settle($refund, 'cover', 7000);

        $this->assertSame([$lineOfFee, 'local goods shortfall_covered -70.00'], $this->allLines());
        $this->assertSame([0, 2000, 0], [$this->acme->balanceCents(), $this->employee()->balanceCents(), $this->openCents()]);
        $this->assertSame(500000 - 7000, app(OperatingSweeps::class)->sweepable(), 'What was used can no longer be swept');
        $this->assertSettledIsSaid();
    }

    public function test_example_d_the_refund_fails_later_with_nothing_settled(): void
    {
        $refund = $this->exampleB();

        $this->assertSame('dashboard refund failed: '.$refund.' $100.00 is back, $30.00 of it as credits', $this->failsInStripe($refund));

        $this->assertSame([...self::EXAMPLE_B, 'employer stripe_credits_returned +30.00'], $this->allLines());
        $this->assertSame([3000, 2000, 0], [$this->acme->balanceCents(), $this->employee()->balanceCents(), $this->openCents()], 'As before the refund');
        $this->assertSame('dashboard refund already recorded: '.$refund, $this->tell($refund, 'refund.updated'));
        $this->assertLedgerInvariant();
        $this->assertEverythingMatches(settledTimes: 1);
    }

    public function test_the_refund_fails_after_it_was_collected(): void
    {
        $refund = $this->exampleB();
        $this->buy(10000);
        $this->settle($refund, 'collect', 7000);

        $this->failsInStripe($refund);

        $this->assertSame('employer stripe_credits_returned +100.00', collect($this->allLines())->last());
        $this->assertSame([13000, 0], [$this->acme->balanceCents(), $this->openCents()], '$30.00 left of the first purchase and all of the second');
        $this->assertEverythingMatches(settledTimes: 1);
    }

    public function test_the_refund_fails_after_it_was_covered(): void
    {
        $refund = $this->exampleB();
        $this->feesEarned();
        $this->settle($refund, 'cover', 7000);

        $this->failsInStripe($refund);

        $this->assertSame(['employer stripe_credits_returned +30.00', 'local goods shortfall_cover_repaid +70.00'], array_slice($this->allLines(), -2));
        $this->assertSame([3000, 500000], [$this->acme->balanceCents(), app(OperatingSweeps::class)->sweepable()], 'Local Goods has all its fees back');
        $this->assertEverythingMatches(settledTimes: 1);
    }

    public function test_the_refund_fails_when_part_was_collected_part_covered_and_part_is_still_open(): void
    {
        $refund = $this->exampleB();
        $this->feesEarned();
        $this->settle($refund, 'cover', 1000);
        $this->buy(2500);
        $this->settle($refund, 'collect', 2500);
        $this->assertSame(3500, $this->openCents());
        $this->assertShortBy(3500);

        $this->failsInStripe($refund);

        $this->assertSame([5500, 500000, 0], [$this->acme->balanceCents(), app(OperatingSweeps::class)->sweepable(), $this->openCents()]);
        $this->assertEverythingMatches(settledTimes: 1);
    }

    // Employees, negative balances, and the pause

    public function test_no_employee_or_merchant_balance_ever_changes(): void
    {
        $balances = fn () => [Employee::orderBy('id')->get()->map->balanceCents()->all(), Merchant::orderBy('id')->get()->map->payableCents()->all()];
        $purchase = $this->buy(10000);
        $this->give(7000);
        $this->spend(5000);
        $before = $balances();
        $lines = fn () => CreditLedgerEntry::where(fn ($q) => $q->whereNotNull('employee_id')->orWhereNotNull('merchant_id'))->count();
        $count = $lines();

        $refund = $this->dashboardRefund($purchase, 10000);
        $this->tell($refund);
        $this->assertSame($before, $balances(), 'After the refund');
        $this->buy(10000);
        $this->settle($refund, 'collect', 7000);
        $this->assertSame($before, $balances(), 'After collecting');
        $this->failsInStripe($refund);
        $this->assertSame($before, $balances(), 'After it failed');

        $this->assertSame($count, $lines(), 'Not one line on an employee or a merchant');
        $this->assertNothingBelowZero();
    }

    public function test_gifts_and_refund_approvals_pause_for_that_employer_only_until_settled(): void
    {
        $other = Employer::orderBy('id')->firstOrFail();
        $refund = $this->exampleB();
        $this->buy(10000);
        $request = $this->askForRefund($this->acme);
        $this->assertGreaterThan(0, $this->acme->balanceCents(), 'It has credits, so only the pause can refuse');

        // Every way to give out credits.
        foreach ([fn () => $this->give(100), fn () => app(CreditLedger::class)->allocateMany($this->acme, [$this->employee()], 100, Occasion::Monthly)] as $gift) {
            $this->assertRefused($gift, 'Giving out credits is paused.');
        }
        $lines = CreditLedgerEntry::count();
        $this->assertRefused(fn () => $this->approve($request, 1000), 'open shortfall of $70.00');
        $this->assertSame([Correction::STATUS_REQUESTED, $lines, 0], [$request->fresh()->status, CreditLedgerEntry::count(), CorrectionAction::count()], 'Nothing was decided or held');

        // Everyone else, and this employer's own staff, carry on.
        app(CreditLedger::class)->allocate($other, $other->employees()->orderBy('id')->firstOrFail(), 100);
        $this->buy(5000, $other);
        $this->assertNotSame(Correction::STATUS_REQUESTED, $this->approve($this->askForRefund($other), 1000)->status);
        $this->spend(500);

        // Settled in part is still open.
        $this->settle($refund, 'collect', 6900);
        $this->assertRefused(fn () => $this->give(100), 'after $1.00 of its credits');

        $this->settle($refund, 'collect', 100);
        $this->give(100);
        $this->assertNotSame(Correction::STATUS_REQUESTED, $this->approve($request, 1000)->status);
        $this->assertNothingBelowZero();
    }

    public function test_the_pause_also_ends_when_the_money_comes_back(): void
    {
        $refund = $this->exampleB();
        $this->assertRefused(fn () => $this->give(100), 'Giving out credits is paused.');

        $this->failsInStripe($refund);

        $this->give(100);
        $this->assertSame(2900, $this->acme->balanceCents());
    }

    public function test_a_refused_app_refund_is_not_sent_again_while_paused_but_can_be_closed(): void
    {
        $this->buy(10000);
        $second = $this->buy(5000);
        $this->stripe->refundFailures = [['Refused.', true]];
        $correction = $this->approve($this->askForRefund($this->acme), 5000);
        $this->assertSame(Correction::STATUS_FAILED, $correction->status);
        $this->give(10000);
        $this->tell($this->dashboardRefund($second, 5000));
        $this->assertSame(5000, $this->openCents(), 'The held credits are not taken twice');

        $refunds = count($this->stripe->refunds);
        $this->assertRefused(fn () => app(CorrectionDecisions::class)->retry($correction->fresh(), $this->admin()), 'open shortfall');
        $this->assertCount($refunds, $this->stripe->refunds);

        app(CorrectionDecisions::class)->close($correction->fresh(), $this->admin(), 'Closed for the example.');
        $this->settle('re_test_dash1', 'collect', 5000);
        $this->assertSame([0, 0], [$this->acme->balanceCents(), $this->openCents()]);
        $this->assertEverythingMatches(settledTimes: 1);
    }

    public function test_the_employer_reads_why_giving_is_paused(): void
    {
        $refund = $this->exampleB();
        $this->assertNotSame('', $refund);
        $this->expectExceptionMessage('Giving out credits is paused. A card payment was refunded in Stripe after $70.00 of its credits had already been given out. Local Goods has to settle that with you first. Credits your team already has still work.');
        $this->give(100);
    }

    // Settling

    public function test_only_a_platform_admin_settles_within_the_limits_and_once_per_click(): void
    {
        $refund = $this->exampleB();
        $change = StripeChange::sole();
        $settle = fn (Role $role) => fn () => app(ShortfallSettlements::class)->settle($change, 'collect', 100, 'Example reason.', $this->signIn($role), 7000, 'fake-key');
        foreach ([Role::BidAdmin, Role::EmployerAdmin, Role::Merchant, Role::Employee, Role::Judge] as $role) {
            $this->assertRefused($settle($role), 'Only a platform admin settles a shortfall.', LogicException::class);
        }

        $this->assertRefused(fn () => $this->settle($refund, 'collect', 100), 'no unspent credits to collect from yet');
        $this->assertRefused(fn () => $this->settle($refund, 'cover', 100), 'no fees earned through Stripe left');
        $this->buy(4000);
        $this->assertRefused(fn () => $this->settle($refund, 'collect', 4001), 'between $0.01 and $40.00');
        $this->assertRefused(fn () => $this->settle($refund, 'collect', 0), 'between $0.01 and $40.00');
        $this->assertRefused(fn () => $this->settle($refund, 'collect', 100, reviewed: 6999), 'has changed since you reviewed it (now $70.00)');
        $this->assertSame(0, StripeShortfallSettlement::count());

        $key = 'a0000000-0000-4000-8000-000000000001';
        $first = $this->settle($refund, 'collect', 4000, $key);
        $again = $this->settle($refund, 'collect', 4000, $key, reviewed: 7000);
        $this->assertSame([$first->id, 1, 3000], [$again->id, StripeShortfallSettlement::count(), $this->openCents()]);

        $this->buy(9000);
        $this->assertRefused(fn () => $this->settle($refund, 'collect', 3001), 'between $0.01 and $30.00');
        $this->settle($refund, 'collect', 3000);
        $this->assertRefused(fn () => $this->settle($refund, 'collect', 1), 'Nothing was settled.');
        $this->assertEverythingMatches(settledTimes: 1);
    }

    // Once only, in any order

    public function test_repeated_late_and_out_of_order_events_move_the_money_once(): void
    {
        $refund = $this->dashboardRefund($this->buy(10000), 4000);
        $created = $this->refundEvent($refund);
        $this->changeRefund($refund, ['status' => 'failed', 'failure_balance_transaction' => 'txn_back']);
        $failed = $this->refundEvent($refund, 'refund.failed');

        // The failure arrives first: Stripe is asked, so both movements are booked, in order.
        $this->postWebhook($failed)->assertOk();
        $this->assertSame(['employer purchase +100.00', 'employer stripe_credits_taken -40.00', 'employer stripe_credits_returned +40.00'], $this->allLines());
        $rows = $this->moneyRows();
        $this->postWebhook($created)->assertOk()->assertJsonPath('outcome', 'dashboard refund already recorded: '.$refund);
        $this->postWebhook($created)->assertOk()->assertJsonPath('outcome', 'duplicate: already handled, nothing changed');
        $this->tell($refund, 'refund.updated');

        $strip = fn ($r) => array_map(fn ($t) => array_map(fn ($x) => array_diff_key($x, ['read_at_ms' => 1, 'updated_at' => 1]), $t), $r);
        $this->assertSame($strip($rows), $strip($this->moneyRows()));
        $this->assertEverythingMatches();
    }

    public function test_several_refunds_of_one_purchase_and_one_missed_event(): void
    {
        $purchase = $this->buy(10000);
        $this->dashboardRefund($purchase, 1000);
        $second = $this->dashboardRefund($purchase, 2500);

        // The first one's event never arrives; the second brings both.
        $this->tell($second);
        $this->assertSame([6500, 2], [$this->acme->balanceCents(), StripeChange::count()]);

        $this->tell($this->dashboardRefund($purchase, 6500));
        $this->assertSame([0, 0, 0], [$this->acme->balanceCents(), $this->openCents(), $purchase->refundableCents()]);
        $this->assertEverythingMatches();
    }

    public function test_when_stripe_cannot_be_read_nothing_is_saved_and_the_same_event_works_later(): void
    {
        $refund = $this->dashboardRefund($this->buy(10000), 4000);
        $event = $this->refundEvent($refund);
        $before = [$this->moneyRows(), StripeEvent::count()];

        $this->stripe->lookupFailures = 1;
        $this->postWebhook($event)->assertStatus(503);
        $this->assertSame($before, [$this->moneyRows(), StripeEvent::count()]);

        $this->postWebhook($event)->assertOk();
        $this->assertSame(6000, $this->acme->balanceCents());
    }

    public function test_a_pending_refund_is_taken_at_once_and_one_that_moved_nothing_is_not(): void
    {
        $purchase = $this->buy(10000);
        $held = $this->dashboardRefund($purchase, 1000, ['status' => 'requires_action', 'balance_transaction' => null]);
        $this->assertSame('refund '.$held.' is requires action; Stripe has moved no money for it', $this->tell($held));
        $this->changeRefund($held, ['status' => 'canceled']);
        $this->tell($held, 'refund.updated');
        $this->assertSame([10000, 0], [$this->acme->balanceCents(), StripeChange::count()]);

        $pending = $this->dashboardRefund($purchase, 4000, ['status' => 'pending']);
        $this->tell($pending);
        $this->assertSame([6000, 'pending'], [$this->acme->balanceCents(), StripeChange::sole()->status]);
        $this->changeRefund($pending, ['status' => 'succeeded']);
        $this->tell($pending, 'refund.updated');
        $this->assertSame([6000, 'succeeded', 1], [$this->acme->balanceCents(), StripeChange::sole()->status, StripeMovement::count()]);
        $this->assertEverythingMatches();
    }

    // Before its payment, and payments that aren't ours

    public function test_a_refund_before_its_payment_waits_and_is_booked_with_it(): void
    {
        [$purchase, $intent] = $this->unpaid(10000);
        $refund = $this->dashboardRefund($purchase, 4000);

        $this->assertSame('refund '.$refund.' is waiting for its payment '.$intent['id'].' to be recorded', $this->tell($refund));
        $this->assertSame([[], StripeChange::STATE_WAITING, 0], [$this->allLines(), StripeChange::sole()->state, StripeMovement::count()]);
        $this->assertTrue(app(SolvencyCheck::class)->now()->passes(), 'Neither the payment nor its refund is in the ledger yet');

        // Stripe can't be read when the payment arrives: neither is recorded, and the event comes again.
        $paid = $this->stripeEvent('payment_intent.succeeded', $intent);
        $this->stripe->lookupFailures = 1;
        $this->postWebhook($paid)->assertStatus(503);
        $this->assertTrue($purchase->fresh()->isPending());

        $this->postWebhook($paid)->assertOk()->assertJsonPath('outcome', 'paid: '.$purchase->reference.'; dashboard refund recorded: '.$refund.' $40.00');
        $this->assertSame(['employer purchase +100.00', 'employer stripe_credits_taken -40.00'], $this->allLines());
        $this->assertSame([StripeChange::STATE_RECORDED, 'payment'], [StripeChange::sole()->state, StripeMovement::sole()->recorded_via]);
        $this->tell($refund, 'refund.updated');
        $this->assertEverythingMatches();
    }

    public function test_a_payment_with_no_refund_waiting_asks_stripe_nothing(): void
    {
        $this->buy(10000);

        $this->assertSame([], $this->stripe->callsOf('lookup'));
    }

    public function test_refunds_of_payments_that_were_never_credited_or_are_not_ours_change_nothing(): void
    {
        $this->buy(10000);
        [$cancelled, $intent] = $this->unpaid(3000);
        CreditPurchase::cancelIfPending($cancelled->id);
        $this->stripe->paymentIntents[] = ['id' => 'pi_test_other', 'metadata' => ['lg_env' => 'scratch', 'lg_instance' => 'not-this-one', 'lg_purchase_token' => 'fake-token-1']];
        $before = $this->moneyRows();

        $this->assertStringStartsWith('ignored: a refund of '.$intent['id'], $this->tell($this->dashboardRefund($cancelled, 3000)));
        $this->assertSame('ignored: not a Local Goods refund', $this->tell($this->dashboardRefund('pi_test_other', 3000)));
        $this->assertSame('ignored: not a Local Goods refund', $this->tell($this->dashboardRefund('pi_test_unknown', 3000)));

        $this->assertSame($before, $this->moneyRows());
    }

    // Fees

    public function test_a_refund_takes_credits_first_and_a_swept_fee_is_a_shortfall(): void
    {
        config(['payments.platform_fee_percent' => '2.5']);
        app(OperatingAccountSetup::class)->create('127.0.0.1');
        $purchase = $this->buy(10000);
        $sweeps = app(OperatingSweeps::class);
        $sweeps->sweep($this->admin(), 200, 'Fees earned this week', 250);

        $this->tell($this->dashboardRefund($purchase, 9900));
        $this->assertSame([100, 50], [$this->acme->balanceCents(), $sweeps->sweepable()], 'All credits, no fee');
        $last = $this->dashboardRefund($purchase, 350);
        $this->tell($last);

        $this->assertSame(['employer stripe_credits_taken -1.00', 'local goods stripe_fees_taken -0.50'], array_slice($this->allLines(), -2));
        $this->assertSame([0, 0, 200], [$this->acme->balanceCents(), $sweeps->sweepable(), $this->openCents()], 'The other $2.00 was already swept');
        $this->assertShortBy(200);

        $this->failsInStripe($last);
        $this->assertSame([100, 50, 0], [$this->acme->balanceCents(), $sweeps->sweepable(), $this->openCents()]);
        $this->assertEverythingMatches(settledTimes: 1);
    }

    public function test_a_refunded_program_fee_that_was_swept_can_only_be_covered(): void
    {
        app(OperatingAccountSetup::class)->create('127.0.0.1');
        $fee = $this->feesEarned();
        $sweeps = app(OperatingSweeps::class);
        $sweeps->sweep($this->admin(), 400000, 'Fees earned this year', 500000);

        $refund = $this->dashboardRefund($fee->stripe_payment_intent_id, 500000);
        $this->tell($refund);

        $this->assertSame('local goods stripe_fees_taken -1000.00', collect($this->allLines())->last());
        $this->assertShortBy(400000);
        $this->assertSame([], app(StripeReconciliation::class)->report()['mismatches']);
        $this->assertRefused(fn () => $this->settle($refund, 'collect', 100), 'no employer to collect from');
        $this->buy(1000);
        $this->give(100); // No employer is paused for it.

        config(['payments.platform_fee_percent' => '20']);
        $this->buy(25000);
        $this->settle($refund, 'cover', 5000);
        $this->assertShortBy(395000);
    }

    // Next to refunds the app made

    public function test_an_app_refund_and_dashboard_refunds_share_one_purchase(): void
    {
        config(['payments.platform_fee_percent' => '2.5']);
        $purchase = $this->buy(10000);
        $correction = $this->approve($this->askForRefund($this->acme), 4000);
        $app = $this->stripe->refunds[0];
        $this->postWebhook($this->stripeEvent('refund.created', $app))->assertOk()->assertJsonPath('outcome', 'card refund recorded: '.$app['id']);
        $this->assertSame([Correction::STATUS_COMPLETED, 0, []], [$correction->fresh()->status, StripeChange::count(), $this->stripe->callsOf('lookup')], 'The new path never ran');

        $this->tell($this->dashboardRefund($purchase, 6250));

        $this->assertSame(['employer stripe_credits_taken -60.00', 'local goods stripe_fees_taken -2.50'], array_slice($this->allLines(), -2));
        $this->assertSame([0, 0, 1], [$this->acme->balanceCents(), $purchase->refundableCents(), StripeChange::count()]);
        $this->postWebhook($this->stripeEvent('refund.updated', $app))->assertOk()->assertJsonPath('outcome', 'card refund already recorded: '.$app['id']);
        $this->assertLedgerInvariant();
        $this->assertEverythingMatches();
    }

    public function test_a_refunded_purchase_pays_for_no_new_transfer_and_no_new_app_refund(): void
    {
        $first = $this->buy(10000);
        $this->give(2000);
        $this->tell($this->dashboardRefund($first, 8000));
        $this->assertSame([0, 0], [$this->acme->balanceCents(), $this->openCents()]);
        $this->spend(1500);
        $this->assertSame($first->id, MerchantPayout::latest('id')->first()->credit_purchase_id, '$20.00 of it is still there');

        $second = $this->buy(5000);
        $this->spend(500);
        $this->assertSame([$first->id, 0], [MerchantPayout::latest('id')->first()->credit_purchase_id, $first->unclaimedCents()]);
        $this->give(1000);
        $this->spend(1000);
        $this->assertSame($second->id, MerchantPayout::latest('id')->first()->credit_purchase_id);

        $plan = $this->approve($this->askForRefund($this->acme), 4000);
        $this->assertSame([$second->id], $plan->actions->pluck('credit_purchase_id')->all());
        $this->assertSame(3000, $this->sentPayouts());
    }

    // Anything uncertain is flagged, never guessed

    public function test_a_refund_that_does_not_add_up_is_flagged_and_booked_once_it_does(): void
    {
        $refund = $this->dashboardRefund($this->buy(10000), 4000);
        $real = $this->stripeRefund($refund);
        $lines = $this->allLines();

        foreach ([DashboardRefunds::NO_MOVEMENT => ['balance_transaction' => null], DashboardRefunds::NOT_USD => ['currency' => 'cad'],
            DashboardRefunds::MORE_THAN_PAID => ['amount' => 10001], DashboardRefunds::NOT_RETURNED => ['status' => 'failed']] as $why => $odd) {
            $this->stripe->refunds = [$odd + $real];
            $this->assertSame('flagged, not recorded: refund '.$refund.' ('.$why.')', $this->tell($refund));
            $this->assertSame(['flagged', $why], [StripeChange::sole()->state, StripeChange::sole()->reason]);
            $this->assertFalse(SolvencyCheckRun::latest()->passed);
        }
        $this->assertSame([$lines, 0], [$this->allLines(), StripeMovement::count()]);

        $this->stripe->refunds = [$real];
        $this->tell($refund);
        $this->assertSame(['recorded', null, 6000], [StripeChange::sole()->state, StripeChange::sole()->reason, $this->acme->balanceCents()]);
        $this->assertEverythingMatches();
    }

    public function test_a_shortfall_never_hides_another_problem_in_the_history(): void
    {
        $refund = $this->exampleB();
        $this->travel(1)->hours();
        // Something else is wrong for a while: $1.00 nobody paid for.
        $extra = ['employer_id' => $this->acme->id, 'type' => 'allocation_out', 'description' => 'Synthetic'];
        CreditLedgerEntry::create(['amount_cents' => 100, 'created_at' => now()] + $extra);
        $this->travel(1)->hours();
        CreditLedgerEntry::create(['amount_cents' => -100, 'created_at' => now()] + $extra);
        $this->travel(1)->hours();
        $this->buy(10000);
        $this->settle($refund, 'collect', 7000);

        $history = app(SolvencyCheck::class)->history();
        $this->assertTrue($history->final->passes());
        $this->assertFalse($history->passed(), 'Settling the refund must not excuse the other $1.00');
        $this->assertSame([0, 1], [count($history->settled), count($history->windows)]);
    }

    /** Demo only: an employer with simulated credits too. The refund is real money, so Stripe's own floor must still say it is short. */
    public function test_a_refund_taken_from_simulated_credits_still_fails_the_stripe_floor(): void
    {
        $this->acme = Employer::orderBy('id')->firstOrFail();
        $purchase = $this->buy(10000, $this->acme);
        $this->give(10000);
        $this->spend(10000);
        $this->assertSame(10000, $this->sentPayouts());

        $refund = $this->dashboardRefund($purchase, 10000);
        $this->tell($refund);

        $now = app(SolvencyCheck::class)->now();
        $this->assertSame([0, 0, 10000], [$this->openCents(), $now->shortfallCents(), $now->stripeShortfallCents()]);
        $this->assertFalse(SolvencyCheckRun::latest()->passed);
        $this->failsInStripe($refund);
        $this->assertEverythingMatches(settledTimes: 1);
    }

    // Old refunds: stripe:check-refunds

    public function test_the_check_finds_every_refund_the_old_code_ignored_and_changes_nothing(): void
    {
        $purchase = $this->buy(10000);
        $this->give(7000);
        $this->dashboardRefund($purchase, 2000);
        $this->dashboardRefund($purchase, 8000);
        $this->dashboardRefund($purchase, 500, ['status' => 'failed', 'failure_balance_transaction' => 'txn_back']);
        $this->dashboardRefund('pi_test_unknown', 900);
        $this->approve($this->askForRefund($this->acme), 100);
        $before = $this->moneyRows();
        $calls = count($this->stripe->calls);

        $this->artisan('stripe:check-refunds')
            ->expectsOutputToContain('Stripe has 3 refunds of them made in its Dashboard.')
            ->expectsOutputToContain('1 refunds the app made, and 1 of payments not recorded here')
            ->expectsOutputToContain('refund re_test_dash1')
            ->expectsOutputToContain('Proposed, NOT made: Book it: $20.00 off Example Employer (synthetic)\'s unspent credits. No shortfall.')
            ->expectsOutputToContain('Stripe $80.00, ledger $0.00.')
            ->expectsOutputToContain('Proposed, NOT made: Book it: $9.00 off Example Employer (synthetic)\'s unspent credits, and $71.00 left as an open shortfall.')
            ->expectsOutputToContain('2 don\'t match.')
            ->assertExitCode(1);

        $this->assertSame($before, $this->moneyRows(), 'It wrote nothing');
        $this->assertSame([], array_diff(array_column(array_slice($this->stripe->calls, $calls), 0), ['lookup']), 'It only read from Stripe');
    }

    public function test_the_check_passes_when_all_are_booked_and_says_when_it_could_not_look(): void
    {
        $this->artisan('stripe:check-refunds')->expectsOutputToContain('Checked 0 card payments')->assertExitCode(0);
        $fee = $this->feesEarned();
        $this->tell($this->dashboardRefund($fee->stripe_payment_intent_id, 100000));
        $refund = $this->dashboardRefund($this->buy(10000), 4000);
        $this->tell($refund);
        $this->failsInStripe($refund);
        $this->artisan('stripe:check-refunds')->expectsOutputToContain('Every one is in the ledger at the amount Stripe shows.')->assertExitCode(0);

        config(['services.stripe.secret' => null]);
        $this->artisan('stripe:check-refunds')->expectsOutputToContain('Nothing was checked')->assertExitCode(2);
    }

    // The page

    public function test_where_the_money_is_adds_up_and_never_says_the_money_was_always_there(): void
    {
        $refund = $this->exampleB();
        $this->signIn(Role::PlatformAdmin);
        $this->get(route('money'))->assertOk()->assertSeeInOrder(['Refunded by hand in Stripe', '−$100.00'])->assertSee('short by $70.00');
        $this->signIn(Role::Judge);
        $this->get(route('money'))->assertOk()->assertDontSee('Refunded by hand in Stripe');

        $this->buy(10000);
        $this->settle($refund, 'collect', 7000);
        $this->signIn(Role::PlatformAdmin);
        $this->get(route('money'))->assertOk()->assertSee('Once, money was short because of a refund made in Stripe. It is settled now.')
            ->assertDontSee('at every moment in the ledger\'s history, the money held covered every promise');
        $this->post(route('admin.solvency.run'))->assertRedirect()->assertSessionHas('status', fn ($s) => str_contains($s, 'It is settled now.') && ! str_contains($s, 'every moment'));
    }

    // Set-up

    /** $100.00 bought, $70.00 given to an employee, $50.00 of it spent, then all $100.00 refunded in Stripe. */
    private function exampleB(): string
    {
        $purchase = $this->buy(10000);
        $this->give(7000);
        $this->spend(5000);
        $refund = $this->dashboardRefund($purchase, 10000);
        $this->assertSame('dashboard refund recorded: '.$refund.' $100.00, $70.00 of it an open shortfall', $this->tell($refund));

        return $refund;
    }

    /** $5,000.00 of fees earned through Stripe: a BID program fee, paid. */
    private function feesEarned(): BidProgramFeePayment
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

    private function askForRefund(Employer $employer): Correction
    {
        return Correction::create(['type' => Correction::TYPE_EMPLOYER_REFUND, 'status' => Correction::STATUS_REQUESTED, 'open_key' => 'employer:'.$employer->id,
            'requested_by_role' => Role::EmployerAdmin->value, 'reason_category' => 'other', 'employer_id' => $employer->id]);
    }

    private function approve(Correction $request, int $cents): Correction
    {
        return app(CorrectionDecisions::class)->approveEmployerRefund($request, $this->admin(), 'Refund.', $cents);
    }

    private function assertRefused(callable $do, string $why, string $class = InvalidArgumentException::class): void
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

    /** Settled: everything passes, but no pass claims the money was always there. */
    private function assertSettledIsSaid(): void
    {
        $history = $this->assertEverythingMatches(settledTimes: 1);
        $this->assertStringContainsString('Once, money was short because of a refund made in Stripe. It is settled now.', $history->summary());
        $this->assertStringNotContainsString('every moment', $history->summary());
        $this->assertSame([true, 1], [SolvencyCheckRun::latest()->passed, SolvencyCheckRun::latest()->failures['settled_count']]);
    }
}
