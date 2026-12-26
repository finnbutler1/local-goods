<?php

namespace Tests\Feature;

use App\Models\Correction;
use App\Models\CorrectionAction;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\MerchantPayout;
use App\Models\Redemption;
use App\Models\SolvencyCheckRun;
use App\Models\StripeChange;
use App\Services\Corrections\CorrectionDecisions;
use App\Services\Corrections\CorrectionProcessor;
use App\Services\CreditLedger;
use App\Services\Payments\OpenShortfalls;
use App\Services\Payments\OperatingSweeps;
use App\Services\Payments\StripeCredits;
use App\Services\Solvency\SolvencyCheck;
use App\Services\Solvency\SolvencyRefused;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SetsPaymentLimits;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * An employer with both simulated credits and credits bought through Stripe
 * (ADR 0051): simulated ones never settle or pay for anything real, so when
 * Stripe takes money that isn't there, a shortfall is always open to settle.
 */
class SimulatedCreditsTest extends TestCase
{
    use MakesCorrections;
    use MakesDashboardRefunds;
    use MakesStripeChanges;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use SetsPaymentLimits;
    use UsesFakeStripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->highPaymentLimits(); // not about the automatic limit (ADR 0053): these payments are over it
        $this->withoutSeededCorrections();
        $this->fakeStripe();
        $this->onboard();
        $this->newEmployer();
    }

    public function test_a_refund_never_comes_off_simulated_credits(): void
    {
        $this->simulatedPurchase(50000);
        $purchase = $this->spentInStripe(10000);

        $refund = $this->dashboardRefund($purchase, 10000);
        $this->assertSame('dashboard refund recorded: '.$refund.' $100.00, $100.00 of it an open shortfall', $this->tell($refund));

        $now = app(SolvencyCheck::class)->now();
        $this->assertSame([50000, 10000, 10000, 10000], [$this->acme->balanceCents(), $this->openCents(), $now->shortfallCents(), $now->stripeShortfallCents()]);
        $this->assertFalse(SolvencyCheckRun::latest()->passed);
        $this->assertRefused(fn () => $this->give(100), 'Giving out credits is paused.');
        $this->failsInStripe($refund);
        $this->assertEverythingMatches(settledTimes: 1);
    }

    /** $100.00 of the $160.00 Stripe took in was paid to a merchant and $100.00 refunded: $60.00 off credits, $40.00 covered, nothing left. */
    public function test_cover_then_normal_spending_pays_only_what_stripe_still_holds(): void
    {
        $this->simulatedPurchase(50000);
        $first = $this->spentInStripe(10000);
        $second = $this->buy(6000);
        $this->give(8000);
        $this->feesEarned();
        $refund = $this->dashboardRefund($first, 10000);
        $this->tell($refund);
        $this->assertSame([42000, 4000, 0], [$this->acme->balanceCents(), $this->openCents(), StripeCredits::leftCents($this->acme->id)]);
        $this->settle($refund, 'cover', 4000);
        $this->assertEverythingMatches(settledTimes: 1);
        $this->assertSame(6000, $second->fresh()->unclaimedCents(), 'By itself this purchase looks unused');

        $sale = $this->spend(5000);

        $this->assertSame([0, 'approved'], [MerchantPayout::where('redemption_id', $sale->id)->count(), $sale->status], 'Cleared as usual, with no Stripe transfer');
        $this->assertSame([10000, 5000], [$this->sentPayouts(), $this->farragut()->owedSimulatedCents() - $this->simulatedBefore()]);
        $this->assertEverythingMatches(settledTimes: 1);

        // The next Stripe purchase pays for real transfers again.
        $this->buy(10000);
        $this->spend(2000);
        $this->assertSame([12000, 8000], [$this->sentPayouts(), StripeCredits::leftCents($this->acme->id)]);
        $this->assertEverythingMatches(settledTimes: 1);
    }

    public function test_collect_never_uses_simulated_credits(): void
    {
        $this->simulatedPurchase(50000);
        $refund = $this->dashboardRefund($this->spentInStripe(10000), 10000);
        $this->tell($refund);

        $this->assertRefused(fn () => $this->settle($refund, 'collect', 10000), 'unspent credits are simulated: no real money was paid for them');
        $this->buy(3000);
        $this->assertRefused(fn () => $this->settle($refund, 'collect', 3001), 'You can settle between $0.01 and $30.00 this way.');
        $this->settle($refund, 'collect', 3000);
        $this->assertSame([50000, 7000], [$this->acme->balanceCents(), $this->openCents()]);
        $this->buy(7000);
        $this->settle($refund, 'collect', 7000);
        $this->assertEverythingMatches(settledTimes: 1);
    }

    /** After a Collect, the newer purchase looks unused by itself, but its money has gone to the refund of the older one. */
    public function test_an_app_refund_to_a_card_never_uses_money_stripe_no_longer_has(): void
    {
        $this->simulatedPurchase(50000);
        $refund = $this->dashboardRefund($this->spentInStripe(10000), 10000);
        $this->tell($refund);
        $this->buy(10000);
        $this->settle($refund, 'collect', 10000);

        $correction = $this->approve($this->askForRefund($this->acme), 10000);

        $this->assertSame([[CorrectionAction::KIND_SIMULATED, 10000]], $correction->actions->map(fn ($a) => [$a->kind, $a->amount_cents])->all(), 'Returned as simulated; no card is refunded');
        $this->assertSame([Correction::STATUS_COMPLETED, 1], [$correction->status, count($this->stripe->refunds)]);
        $this->assertEverythingMatches(settledTimes: 1);
    }

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        return array_combine(array_map(fn ($n) => 'seed '.$n, range(1, 10)), array_map(fn ($n) => [$n], range(1, 10)));
    }

    /** Both kinds, in random orders: Stripe never holds less for customers than it should without an open shortfall that says so. */
    #[DataProvider('seeds')]
    public function test_whenever_solvency_fails_there_is_a_shortfall_to_settle(int $seed): void
    {
        $this->simulatedPurchase(10000);
        $this->play($seed, simulatedToo: true, after: function (string $where) {
            $now = app(SolvencyCheck::class)->now();
            $open = $this->openCents();
            $this->assertTrue($now->passes() || $open > 0, $where.': '.$now->problem());
            $customers = $now->stripeInCents - $now->stripeOutCents - app(OperatingSweeps::class)->stripeEarnedAvailable();
            $this->assertGreaterThanOrEqual(-$open, $customers, $where.': Stripe is short of more than the shortfall says');
            $this->assertGreaterThanOrEqual(0, StripeCredits::leftCents($this->acme->id), $where);
        });
        $this->assertSame([], app(SolvencyCheck::class)->recordsAgree());
        $this->assertNothingBelowZero();
    }

    /** So for such an employer every limit made with StripeCredits changes nothing. */
    #[DataProvider('seeds')]
    public function test_the_new_limit_never_applies_to_an_employer_with_only_stripe_credits(int $seed): void
    {
        $this->play($seed, simulatedToo: false, after: fn (string $where) => $this->assertGreaterThanOrEqual(
            $this->acme->balanceCents() + $this->employee(0)->balanceCents() + $this->employee(1)->balanceCents(), StripeCredits::leftCents($this->acme->id), $where));
    }

    // credits:check-mixed

    public function test_it_lists_only_employers_with_both_kinds_and_writes_nothing(): void
    {
        $this->buy(10000);
        $this->artisan('credits:check-mixed')->expectsOutputToContain('0 have both kinds.')->doesntExpectOutputToContain('Example Employer')->assertExitCode(0);

        $this->simulatedPurchase(2500);
        $before = $this->moneyRows();
        $calls = count($this->stripe->calls ?? []);
        $this->artisan('credits:check-mixed')->expectsOutputToContain('1 have both kinds.')
            ->expectsTable(['Employer', 'Bought, simulated', 'Bought through Stripe', 'Stripe credits not used yet', 'Not given out (both kinds)', 'Open shortfall'],
                [['#'.$this->acme->id.' Example Employer (synthetic)', '$25.00', '$100.00', '$100.00', '$125.00', '$0.00']])
            ->expectsOutputToContain('Read-only: nothing was changed.')->assertExitCode(0);
        $this->assertSame([$before, $calls], [$this->moneyRows(), count($this->stripe->calls ?? [])]);
    }

    // Set-up

    /** Bought while Stripe was off, or by the seed: no money behind it. */
    private function simulatedPurchase(int $cents): void
    {
        $this->travel(1)->minutes();
        $ledger = app(CreditLedger::class);
        $ledger->payPurchase($ledger->requestPurchase($this->acme, $cents, 'SIM-'.(CreditPurchase::max('id') + 1)));
    }

    /** Bought through Stripe, given out and spent: a real transfer has paid the merchant all of it. */
    private function spentInStripe(int $cents): CreditPurchase
    {
        $purchase = $this->buy($cents);
        $this->give($cents);
        $this->spend($cents);
        $this->assertSame(0, $purchase->unclaimedCents());

        return $purchase;
    }

    private function sentPayouts(): int
    {
        return (int) MerchantPayout::where('status', MerchantPayout::STATUS_SENT)->whereNotNull('credit_purchase_id')->sum('amount_cents');
    }

    /** What the seed left owed to the merchant as simulated. */
    private function simulatedBefore(): int
    {
        return (int) CreditLedgerEntry::where('merchant_id', $this->farragut()->id)->where('id', '<=', $this->firstLine)->sum('amount_cents');
    }

    /**
     * Twenty-five random operations, chosen before any runs so nothing else
     * can change the order; what is refused changes nothing.
     */
    private function play(int $seed, bool $simulatedToo, callable $after): void
    {
        mt_srand($seed);
        $plan = array_map(fn () => [['buy', 'buy', 'give', 'give', 'spend', 'spend', 'spend', 'sale refund', 'employer refund', 'refund', 'refund', 'dispute', 'settle', 'settle'][mt_rand(0, 13)],
            mt_rand(1, 50) * 100, mt_rand(0, 1000)], range(1, 25));
        $this->feesEarned();
        $this->buy(10000);
        $disputed = [];

        foreach ($plan as $step => [$what, $cents, $pick]) {
            $this->travel(1)->minutes();
            $paid = CreditPurchase::where('employer_id', $this->acme->id)->where('status', CreditPurchase::STATUS_PAID)->orderBy('id')->get();
            $purchase = $paid[$pick % $paid->count()];
            $employee = $this->employee($pick % 2);
            $sales = Redemption::where('employee_id', $employee->id)->orderBy('id')->get();
            $open = OpenShortfalls::byChange($this->acme->id);
            $refunded = collect($this->stripe->refunds)->where('payment_intent', $purchase->stripe_payment_intent_id)->where('status', '!=', 'failed')->sum('amount');
            try {
                match (true) {
                    $what === 'buy' => $simulatedToo && $pick % 2 ? $this->simulatedPurchase($cents) : $this->buy($cents),
                    $what === 'give' => $this->give($cents, $pick % 2),
                    $what === 'spend' && $employee->balanceCents() > 0 => $this->spend(min($cents, $employee->balanceCents()), $pick % 2),
                    $what === 'sale refund' && $sales->isNotEmpty() => $this->refundSale($sales[$pick % $sales->count()], $cents),
                    $what === 'employer refund' => $this->refundEmployer($cents),
                    $what === 'refund' && $refunded + $cents <= $purchase->totalCents() => $this->tell($this->dashboardRefund($purchase, $cents)),
                    $what === 'dispute' && ! in_array($purchase->id, $disputed, true) => [$disputed[] = $purchase->id, $this->tellDispute($this->dispute($purchase, $purchase->totalCents()))],
                    $what === 'settle' && $open !== [] => $this->settle(StripeChange::find(array_key_first($open))->stripe_id, $pick % 2 ? 'collect' : 'cover', reset($open)),
                    default => null,
                };
            } catch (InvalidArgumentException|SolvencyRefused) {
                // Refused: nothing changed, and the checks below still hold.
            }
            $after("seed $seed step $step ($what)");
        }
    }

    private function refundSale(Redemption $sale, int $cents): void
    {
        $request = $this->refundRequest($sale);
        try {
            $done = app(CorrectionDecisions::class)->approveRedemptionRefund($request, $this->admin(), 'Refund.', [], min($cents, $sale->amount_cents));
        } catch (InvalidArgumentException $e) {
            $request->update(['status' => Correction::STATUS_REJECTED, 'open_key' => null]);

            throw $e;
        }
        foreach ($done->actions()->where('kind', CorrectionAction::KIND_TRANSFER_REVERSAL)->whereNotNull('stripe_id')->get() as $action) {
            app(CorrectionProcessor::class)->confirmReversal(collect($this->stripe->findReversals($action->payout->stripe_transfer_id))->firstWhere('id', $action->stripe_id), now());
        }
    }

    private function refundEmployer(int $cents): void
    {
        $request = $this->askForRefund($this->acme);
        try {
            $done = $this->approve($request, $cents);
        } catch (InvalidArgumentException $e) {
            $request->update(['status' => Correction::STATUS_REJECTED, 'open_key' => null]);

            throw $e;
        }
        $done->actions()->where('kind', CorrectionAction::KIND_CARD_REFUND)->whereNotNull('stripe_id')->pluck('stripe_id')->each(fn ($id) => $this->tell($id));
    }
}
