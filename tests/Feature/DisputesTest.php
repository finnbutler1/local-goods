<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Correction;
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
use App\Services\Corrections\CorrectionDecisions;
use App\Services\CreditLedger;
use App\Services\Payments\CardPaymentChanges;
use App\Services\Payments\OpenShortfalls;
use App\Services\Payments\OperatingSweeps;
use App\Services\Reports\AddingUp;
use App\Services\Solvency\SolvencyCheck;
use App\Services\Solvency\SolvencyRefused;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * Card payments disputed by the cardholder (ADR 0051): Stripe takes the money
 * when the dispute opens and gives it back only if it is won. Synthetic data,
 * a fake Stripe that answers in the shape of the trial.
 */
class DisputesTest extends TestCase
{
    use MakesCorrections;
    use MakesDashboardRefunds;
    use MakesStripeChanges;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use UsesFakeStripe;

    private const BEFORE = [
        'employer purchase +100.00',
        'employer allocation_out -70.00', 'employee allowance +70.00',
        'employee redemption -50.00', 'merchant merchant_earned +50.00', 'merchant payout -50.00',
    ];

    private const OPENED = [...self::BEFORE, 'employer stripe_credits_taken -30.00'];

    /** The random sequences' own generator: Faker reseeds mt_rand() when its old objects are freed. */
    private Randomizer $random;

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

    // Finn's worked examples: $100.00 bought, $70.00 given, $50.00 spent, then all $100.00 disputed

    public function test_opened(): void
    {
        $dispute = $this->exampleB();

        $this->assertSame(self::OPENED, $this->allLines());
        $this->assertBalances(employer: 0, open: 7000);
        $this->assertShortBy(7000);
        $this->assertSame('dispute already recorded: '.$dispute.', needs response', $this->tellDispute($dispute, 'charge.dispute.funds_withdrawn'));
        $this->assertSame(self::OPENED, $this->allLines());
        $this->assertLedgerInvariant();
    }

    public function test_lost(): void
    {
        $dispute = $this->exampleB();

        $this->assertSame('dispute already recorded: '.$dispute.', lost', $this->lost($dispute));

        $this->assertSame(self::OPENED, $this->allLines(), 'Nothing more is taken');
        $this->assertBalances(employer: 0, open: 7000);
        $this->assertShortBy(7000);
        $this->assertSame(['lost', 'recorded'], [StripeChange::sole()->status, StripeChange::sole()->state]);
        $this->feesEarned();
        $this->settle($dispute, 'cover', 7000);
        $this->assertEverythingMatches(settledTimes: 1);
    }

    public function test_won_while_the_shortfall_is_open(): void
    {
        $dispute = $this->exampleB();

        $this->assertSame('dispute won: '.$dispute.' $100.00 is back, $30.00 of it as credits', $this->won($dispute));

        $this->assertSame([...self::OPENED, 'employer stripe_credits_returned +30.00'], $this->allLines());
        $this->assertBalances(employer: 3000, open: 0);
        $this->assertEverythingMatches(settledTimes: 1);
        $this->give(100);
    }

    public function test_won_after_cover(): void
    {
        $dispute = $this->exampleB();
        $this->feesEarned();
        $this->settle($dispute, 'cover', 7000);

        $this->won($dispute);

        $this->assertSame([...self::OPENED, 'local goods bid_program_fee +5000.00', 'local goods shortfall_covered -70.00',
            'employer stripe_credits_returned +30.00', 'local goods shortfall_cover_repaid +70.00'], $this->allLines());
        $this->assertBalances(employer: 3000, open: 0);
        $this->assertSame(500000, app(OperatingSweeps::class)->sweepable(), 'Local Goods has its fees back');
        $this->assertEverythingMatches(settledTimes: 1);
    }

    public function test_won_after_collect(): void
    {
        $dispute = $this->exampleB();
        $this->buy(10000);
        $this->settle($dispute, 'collect', 7000);

        $this->won($dispute);

        $this->assertSame([...self::OPENED, 'employer purchase +100.00', 'employer shortfall_collected -70.00', 'employer stripe_credits_returned +100.00'], $this->allLines());
        $this->assertBalances(employer: 13000, open: 0);
        $this->assertEverythingMatches(settledTimes: 1);
    }

    public function test_an_inquiry_only_is_noted_and_takes_nothing(): void
    {
        $purchase = $this->beforeTheDispute();
        $inquiry = $this->dispute($purchase, 10000, 'warning_needs_response');

        $this->assertSame('dispute '.$inquiry.' is an inquiry (warning needs response); no money has moved', $this->tellDispute($inquiry));

        $this->assertSame(self::BEFORE, $this->allLines());
        $this->assertBalances(employer: 3000, open: 0);
        $this->assertSame(['flagged', 0], [StripeChange::sole()->state, StripeMovement::count()]);
        $this->changeDispute($inquiry, ['status' => 'warning_closed']);
        $this->tellDispute($inquiry, 'charge.dispute.closed');
        $this->assertSame([self::BEFORE, 'warning_closed'], [$this->allLines(), StripeChange::sole()->status]);
        $this->assertEverythingMatches();
        $this->give(100);
        $this->assertGreaterThan(0, $purchase->fresh()->refundableCents(), 'Stripe still allows a refund during an inquiry');
    }

    public function test_an_inquiry_that_becomes_a_dispute_takes_the_money_then(): void
    {
        $inquiry = $this->dispute($this->buy(10000), 10000, 'warning_needs_response');
        $this->tellDispute($inquiry);
        $this->changeDispute($inquiry, ['status' => 'needs_response', 'balance_transactions' => [$this->disputeMove($inquiry, -10000, 1500)]]);

        $this->tellDispute($inquiry, 'charge.dispute.funds_withdrawn');

        $this->assertSame(['employer purchase +100.00', 'employer stripe_credits_taken -100.00'], $this->allLines());
        $this->assertSame('recorded', StripeChange::sole()->state);
        $this->assertEverythingMatches();
    }

    // Stripe's $15.00 dispute fee: shown, never booked

    public function test_the_dispute_fee_is_shown_and_never_booked(): void
    {
        $dispute = $this->dispute($this->buy(10000), 4000);
        $this->tellDispute($dispute);
        $this->tellDispute($dispute, 'charge.dispute.funds_withdrawn');

        $movement = StripeMovement::sole();
        $this->assertSame([-4000, 1500], [$movement->amount_cents, $movement->fee_cents], 'Kept apart from the disputed amount');
        $this->assertSame(['employer purchase +100.00', 'employer stripe_credits_taken -40.00'], $this->allLines(), 'No line has the $15.00, or $55.00');
        $this->assertSame(4000, app(SolvencyCheck::class)->now()->takenInStripeCents);
        $this->assertSame(0, (int) CreditLedgerEntry::where('platform', true)->where('id', '>', $this->firstLine)->sum('amount_cents'));
        $this->assertEverythingMatches();

        $this->signIn(Role::PlatformAdmin);
        $this->get(route('money'))->assertOk()->assertSeeInOrder(['Taken back in Stripe (refunds made there, and disputes)', '−$40.00'])
            ->assertSee('data-dispute-fees', false)->assertSeeInOrder(['Not counted above: Stripe also charged', '$15.00', 'in dispute fees', 'are not in this ledger']);
        $this->signIn(Role::Judge);
        $this->get(route('money'))->assertOk()->assertDontSee('data-dispute-fees', false);

        // Winning gives back the amount, not the fee: still shown once, still not booked.
        $this->won($dispute);
        $this->assertSame([1500, 10000], [(int) StripeMovement::sum('fee_cents'), $this->acme->balanceCents()]);
        $this->assertEverythingMatches();
    }

    // A refund and a dispute of the same purchase

    /** Stripe can take a refund and then a dispute for the whole payment: $140.00 of a $100.00 purchase. */
    public function test_a_refund_and_a_dispute_never_take_more_from_the_employer_than_it_paid(): void
    {
        $purchase = $this->buy(10000);
        $this->buy(20000);
        $this->tell($this->dashboardRefund($purchase, 4000));
        $dispute = $this->dispute($purchase, 10000);

        $this->assertSame('dispute recorded: '.$dispute.' $100.00, $40.00 of it an open shortfall', $this->tellDispute($dispute));

        $this->assertSame(['employer stripe_credits_taken -40.00', 'employer stripe_credits_taken -60.00'], array_slice($this->allLines(), -2));
        $this->assertSame([20000, 0], [$this->acme->balanceCents(), CardPaymentChanges::stillTakeable($purchase)], 'All of its other purchase is untouched');
        $this->assertShortBy(4000);
        $this->assertRefused(fn () => $this->settle($dispute, 'collect', 1), 'already given back all it paid for this purchase, so the rest can only be covered');
        $this->feesEarned();
        $this->settle($dispute, 'cover', 4000);
        $this->assertEverythingMatches(settledTimes: 1);

        $this->won($dispute);
        $this->assertSame([26000, 500000], [$this->acme->balanceCents(), app(OperatingSweeps::class)->sweepable()], 'Only the $40.00 refund is left');
        $this->assertEverythingMatches(settledTimes: 1);
    }

    /** @return list<array{int}> */
    public static function seeds(): array
    {
        return array_map(fn ($n) => [$n], range(1, 12));
    }

    /**
     * Refunds and disputes of one purchase opening, failing, being won and
     * lost, collected and covered, in random orders: after every step the
     * employer has given back at most what it paid, and nothing is negative.
     */
    #[DataProvider('seeds')]
    public function test_no_order_of_events_takes_back_more_than_was_paid(int $seed): void
    {
        $this->random = new Randomizer(new Mt19937($seed));
        config(['payments.platform_fee_percent' => '2.5']);
        $purchase = $this->buy(10000);
        $this->feesEarned();
        $this->give($this->random->getInt(1, 9) * 1000);
        $this->buy($this->random->getInt(1, 3) * 5000);
        $employees = $this->employee()->balanceCents();
        $bought = $this->acme->balanceCents();
        $refunds = $disputes = [];
        $refunded = 0;
        $covered = false;

        for ($step = 0; $step < 9; $step++) {
            $open = StripeChange::pluck('stripe_id')->filter(fn ($id) => $this->openOf($id) > 0)->values();
            match ($this->random->getInt(0, 5)) {
                0 => $refunded + ($cents = $this->random->getInt(1, 60) * 100) <= 10250 ? [$this->tell($refunds[] = $this->dashboardRefund($purchase, $cents)), $refunded += $cents] : null,
                1 => $disputes === [] ? $this->tellDispute($disputes[] = $this->dispute($purchase, $this->random->getInt(50, 102) * 100)) : null,
                2 => ($id = array_pop($refunds)) !== null ? [$refunded -= $this->stripeRefund($id)['amount'], $this->failsInStripe($id)] : null,
                3 => $disputes !== [] && $this->stripeDispute($disputes[0])['status'] === 'needs_response' ? ($this->random->getInt(0, 1) ? $this->won($disputes[0]) : $this->lost($disputes[0])) : null,
                4 => $open->isNotEmpty() ? $this->trySettle($open[0], 'collect') : null,
                5 => $open->isNotEmpty() ? $covered = $this->trySettle($open[0], 'cover') || $covered : null,
            };

            $takenFromEmployer = $bought - $this->acme->balanceCents();
            $this->assertGreaterThanOrEqual(0, $takenFromEmployer, "seed $seed step $step: never gives back more than was taken");
            $this->assertLessThanOrEqual(10250, $takenFromEmployer, "seed $seed step $step: never takes more than the \$102.50 paid");
            $this->assertSame($employees, $this->employee()->balanceCents());
            $check = app(SolvencyCheck::class);
            $this->assertSame([], $check->recordsAgree());
            $this->assertSame($this->openCents(), $check->now()->shortfallCents(), "seed $seed step $step");
            $this->assertSame(0, $check->now()->surplusCents());
            $this->assertSame([], AddingUp::problems(), "seed $seed step $step: the reports' figures add up (ADR 0060)");
        }
        $this->assertNothingBelowZero();
    }

    // Once only, in any order

    public function test_events_in_any_order_book_each_movement_once(): void
    {
        $dispute = $this->dispute($this->buy(10000), 10000);
        $created = $this->stripeEvent('charge.dispute.created', $this->stripeDispute($dispute));

        // Won before any earlier event arrived: Stripe is asked, so both movements are booked, in order.
        $this->assertStringStartsWith('dispute recorded: '.$dispute.' $100.00; dispute won: '.$dispute, $this->won($dispute));
        $lines = ['employer purchase +100.00', 'employer stripe_credits_taken -100.00', 'employer stripe_credits_returned +100.00'];
        $this->assertSame($lines, $this->allLines());

        $this->postWebhook($created)->assertOk()->assertJsonPath('outcome', 'dispute already recorded: '.$dispute.', won');
        $this->postWebhook($created)->assertOk()->assertJsonPath('outcome', 'duplicate: already handled, nothing changed');
        $this->assertSame([$lines, 'won'], [$this->allLines(), StripeChange::sole()->status]);
        $this->assertEverythingMatches();
    }

    public function test_when_stripe_cannot_be_read_nothing_is_saved_and_the_same_event_works_later(): void
    {
        $event = $this->stripeEvent('charge.dispute.created', $this->stripeDispute($this->dispute($this->buy(10000), 10000)));
        $before = [$this->moneyRows(), StripeEvent::count()];

        $this->stripe->lookupFailures = 1;
        $this->postWebhook($event)->assertStatus(503);
        $this->assertSame($before, [$this->moneyRows(), StripeEvent::count()]);

        $this->postWebhook($event)->assertOk();
        $this->assertSame(0, $this->acme->balanceCents());
    }

    public function test_a_dispute_and_a_refund_before_their_payment_wait_and_are_booked_with_it(): void
    {
        [$purchase, $intent] = $this->unpaid(10000);
        $dispute = $this->dispute($purchase, 3000);
        $this->assertSame('dispute '.$dispute.' is waiting for its payment '.$intent['id'].' to be recorded', $this->tellDispute($dispute));
        $this->tell($this->dashboardRefund($purchase, 2000));
        $this->assertSame([[], 0], [$this->allLines(), StripeMovement::count()]);

        $this->postWebhook($this->stripeEvent('payment_intent.succeeded', $intent))->assertOk();

        $this->assertEqualsCanonicalizing(['employer purchase +100.00', 'employer stripe_credits_taken -30.00', 'employer stripe_credits_taken -20.00'], $this->allLines());
        $this->assertSame(0, StripeChange::where('state', 'waiting')->count());
        $this->assertEverythingMatches();
    }

    public function test_disputes_of_payments_that_are_not_ours_change_nothing(): void
    {
        $this->buy(10000);
        $this->stripe->paymentIntents[] = ['id' => 'pi_test_other', 'metadata' => ['lg_env' => 'scratch', 'lg_instance' => 'not-this-one', 'lg_purchase_token' => 'fake-token-1']];
        $before = $this->moneyRows();

        foreach (['pi_test_other', 'pi_test_unknown'] as $payment) {
            $this->assertSame('ignored: not a Local Goods payment', $this->tellDispute($this->dispute($payment, 3000)));
        }

        $this->assertSame($before, $this->moneyRows());
    }

    public function test_what_does_not_add_up_is_flagged_and_booked_once_it_does(): void
    {
        $dispute = $this->dispute($this->buy(10000), 10000);
        $real = $this->stripeDispute($dispute);
        $out = $real['balance_transactions'][0];

        foreach ([CardPaymentChanges::NO_MOVEMENT => [], CardPaymentChanges::NOT_USD => [['currency' => 'cad'] + $out], CardPaymentChanges::MORE_THAN_PAID => [['amount' => -10001] + $out],
            CardPaymentChanges::MORE_RETURNED => [$out, ['id' => 'txn_too_much', 'amount' => 10001] + $out]] as $why => $moves) {
            $this->changeDispute($dispute, ['balance_transactions' => $moves]);
            $this->assertSame('flagged, not recorded: dispute '.$dispute.' ('.$why.')', $this->tellDispute($dispute));
            $this->assertFalse(SolvencyCheckRun::latest()->passed, 'A person must look');
        }
        $this->assertSame([['employer purchase +100.00'], 0], [$this->allLines(), StripeMovement::count()]);

        $this->changeDispute($dispute, ['balance_transactions' => [$out]]);
        $this->tellDispute($dispute);
        $this->assertSame(0, $this->acme->balanceCents());
        $this->assertEverythingMatches();
    }

    // What else changes while a dispute is open

    public function test_no_employee_or_merchant_loses_anything_and_only_that_employer_is_paused(): void
    {
        $purchase = $this->beforeTheDispute();
        $balances = fn () => [Employee::orderBy('id')->get()->map->balanceCents()->all(), Merchant::orderBy('id')->get()->map->payableCents()->all()];
        $before = $balances();
        $dispute = $this->dispute($purchase, 10000);
        $this->tellDispute($dispute);
        $this->assertSame($before, $balances());

        $this->buy(10000);
        $this->assertRefused(fn () => $this->give(100), 'Giving out credits is paused.');
        $other = Employer::orderBy('id')->firstOrFail();
        app(CreditLedger::class)->allocate($other, $other->employees()->orderBy('id')->firstOrFail(), 100);
        $this->settle($dispute, 'collect', 7000);
        $this->give(100);
        $this->assertNothingBelowZero();
    }

    /** Stripe refuses a refund of a payment whose dispute is open or lost (trial), so the app never sends one. */
    public function test_an_app_refund_leaves_out_a_payment_with_an_open_or_lost_dispute(): void
    {
        $older = $this->buy(10000);
        $newer = $this->buy(10000);
        $dispute = $this->dispute($newer, 2000);
        $this->tellDispute($dispute);
        $this->assertSame([10000, 0], [$older->refundableCents(), $newer->refundableCents()]);

        $request = $this->askForRefund($this->acme);
        $this->assertRefused(fn () => $this->approve($request, 15000), 'Only $100.00 can go back to the payments that bought these credits. Stripe refuses refunds of a payment with an open or lost dispute.');
        $this->assertSame([$older->id], $this->approve($request, 3000)->actions->pluck('credit_purchase_id')->all());

        $this->lost($dispute);
        $this->assertSame(0, $newer->refundableCents());
        $this->won($dispute);
        $this->assertSame(10000, $newer->refundableCents(), 'Won: Stripe allows it again');
    }

    /** An app refund on its way when the dispute opens: its credits are held, so they are not taken as well. */
    public function test_a_dispute_while_an_app_refund_is_stuck_never_takes_the_held_credits_too(): void
    {
        $purchase = $this->buy(10000);
        $this->buy(5000);
        $this->stripe->refundFailures = [['Refused.', true], ['Refused.', true]];
        $stuck = $this->approve($this->askForRefund($this->acme), 9000);
        $this->assertSame([Correction::STATUS_FAILED, 6000], [$stuck->status, $this->acme->balanceCents()]);

        $dispute = $this->dispute($purchase, 10000);
        $this->tellDispute($dispute);
        $this->assertSame([0, 4000], [$this->acme->balanceCents(), $this->openCents()], '$40.00 of that purchase is held for the refund');

        app(CorrectionDecisions::class)->close($stuck, $this->admin(), 'Disputed now.');
        $this->settle($dispute, 'collect', 4000);
        $this->assertSame([5000, 0], [$this->acme->balanceCents(), $this->openCents()], 'Its other purchase is whole');
        $this->assertEverythingMatches(settledTimes: 1);
    }

    public function test_a_disputed_purchase_pays_for_no_new_transfer(): void
    {
        $first = $this->buy(10000);
        $this->give(5000);
        $this->tellDispute($this->dispute($first, 5000));
        $second = $this->buy(5000);
        $this->tellDispute($this->dispute($first, 5000));
        $this->assertSame(0, $first->refundableCents());
        $this->spend(1000);
        $this->assertSame($second->id, MerchantPayout::latest('id')->first()->credit_purchase_id);
    }

    public function test_a_disputed_program_fee_comes_off_fees_only(): void
    {
        $fee = $this->feesEarned();
        $dispute = $this->dispute($fee->stripe_payment_intent_id, 500000);

        $this->tellDispute($dispute);
        $this->assertSame('local goods stripe_fees_taken -5000.00', collect($this->allLines())->last());
        $this->assertSame(0, app(OperatingSweeps::class)->sweepable());
        $this->won($dispute);
        $this->assertSame(500000, app(OperatingSweeps::class)->sweepable());
        $this->assertEverythingMatches();
    }

    /** The trial's own events, about one of our payments. */
    public function test_the_real_shapes_from_the_trial(): void
    {
        $purchase = $this->buy(10000);
        $steps = ['10-charge-dispute-created' => 8000, '11-charge-dispute-funds_withdrawn' => 8000, '15-charge-dispute-updated' => 8000,
            '16-charge-dispute-funds_reinstated' => 10000, '17-charge-dispute-closed' => 10000];
        foreach ($steps as $file => $balance) {
            $event = json_decode(file_get_contents(__DIR__.'/../Fixtures/stripe/dashboard/event-'.$file.'.json'), true);
            $this->stripe->disputes = [$object = ['payment_intent' => 'pi_test_ex'.$purchase->id] + $event['data']['object']];
            $this->postWebhook($this->stripeEvent($event['type'], $object))->assertOk();
            $this->assertSame($balance, $this->acme->balanceCents(), $file);
        }
        $this->assertSame([2, 1500], [StripeMovement::count(), (int) StripeMovement::sum('fee_cents')]);
        $this->assertEverythingMatches();
    }

    // Set-up

    /** $100.00 bought, $70.00 given to an employee, $50.00 of it spent. */
    private function beforeTheDispute(): CreditPurchase
    {
        $purchase = $this->buy(10000);
        $this->give(7000);
        $this->spend(5000);

        return $purchase;
    }

    private function exampleB(): string
    {
        $dispute = $this->dispute($this->beforeTheDispute(), 10000);
        $this->assertSame('dispute recorded: '.$dispute.' $100.00, $70.00 of it an open shortfall', $this->tellDispute($dispute));

        return $dispute;
    }

    private function assertBalances(int $employer, int $open): void
    {
        $this->assertSame([$employer, 2000, $open], [$this->acme->balanceCents(), $this->employee()->balanceCents(), $this->openCents()]);
    }

    private function openOf(string $id): int
    {
        return OpenShortfalls::of(StripeChange::where('stripe_id', $id)->sole()->id)['open'];
    }

    private function trySettle(string $id, string $method): bool
    {
        try {
            $this->settle($id, $method, max(1, intdiv($this->openOf($id), $this->random->getInt(1, 2))));

            return true;
        } catch (InvalidArgumentException|SolvencyRefused) {
            return false;
        }
    }
}
