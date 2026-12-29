<?php

namespace Tests\Feature;

use App\Enums\DenialReason;
use App\Models\CreditLedgerEntry as E;
use App\Models\Employer;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\Payments\OpenShortfalls;
use App\Services\Payments\PayAgain;
use App\Services\RedemptionReviewService;
use App\Services\RedemptionService;
use App\Services\Reports\AddingUp;
use App\Services\Reports\Measures as M;
use App\Support\PurchaseStory;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SetsPaymentLimits;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/** The figures on every page and report add up (ADR 0060), after everything that can happen to money. Synthetic data, a fake Stripe. */
class MeasuresTest extends TestCase
{
    use MakesCorrections, MakesDashboardRefunds, RefreshDatabase, SeedsOnAFixedDate, SetsPaymentLimits, UsesFakeStripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->highPaymentLimits();
        $this->fakeStripe();
        $this->onboard();
        $this->newEmployer();
    }

    /** Both sums hold, and Acme's figures are exactly these; every figure not named is zero. @param array<string, int> $figures in cents */
    private function assertFigures(array $figures, string $after): void
    {
        $this->assertSame([], AddingUp::problems(), $after);
        $credits = M::employer($this->acme)->credits();
        $this->assertEquals($figures, array_filter($credits), $after);
        $this->assertSame(OpenShortfalls::forEmployer($this->acme->id), $credits[M::SHORT_OPEN], $after);
    }

    /** $100.00 bought, $70.00 given, $50.00 spent. */
    private function usual(): object
    {
        $purchase = $this->buy(10000);
        $this->give(7000);
        $this->spend(5000);
        $this->assertFigures([M::BOUGHT => 10000, M::GIVEN => 7000, M::SPENT => 5000, M::WITH_EMPLOYEES => 2000, M::NOT_GIVEN => 3000], 'to begin with');

        return $purchase;
    }

    private const AFTER_ALL_TAKEN = [M::BOUGHT => 10000, M::GIVEN => 7000, M::SPENT => 5000, M::WITH_EMPLOYEES => 2000, M::REFUNDED => 10000];

    public function test_the_demo_data_adds_up_at_any_moment(): void
    {
        $this->assertSame([], AddingUp::problems());
        foreach (['2026-09-15', '2026-10-01', '2026-10-13 15:00'] as $day) {
            $at = now()->parse($day, 'America/New_York');
            $everything = M::district();
            $this->assertSame([], AddingUp::sum($day, 'bought', M::BOUGHT_SUM, $everything->credits($at)));
            $this->assertSame([], AddingUp::sum($day, 'spent', M::SPENT_SUM, $everything->payouts($at)));
        }
    }

    public function test_a_payment_waits_and_is_approved_or_not(): void
    {
        $this->buy(10000);
        $this->give(7000);
        $hold = function (int $cents): Redemption {
            $this->travel(1)->minutes();
            $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(90, 'hold'));

            return app(RedemptionService::class)->redeem($this->employee(), $this->farragut(), $cents);
        };
        $first = $hold(1000);
        $this->assertFigures([M::BOUGHT => 10000, M::GIVEN => 7000, M::WAITING => 1000, M::WITH_EMPLOYEES => 6000, M::NOT_GIVEN => 3000], 'held');
        app(RedemptionReviewService::class)->approve($first, $this->admin(), 'Example reason.');
        $this->assertFigures([M::BOUGHT => 10000, M::GIVEN => 7000, M::SPENT => 1000, M::WITH_EMPLOYEES => 6000, M::NOT_GIVEN => 3000], 'approved');
        app(RedemptionReviewService::class)->deny($hold(500), $this->admin(), 'Example reason.', DenialReason::SuspectedAbuse);
        $this->assertFigures([M::BOUGHT => 10000, M::GIVEN => 7000, M::SPENT => 1000, M::WITH_EMPLOYEES => 5500, M::NOT_GIVEN => 3500], 'not approved, back to the employer');
    }

    public function test_a_full_refund_after_spending(): void
    {
        $purchase = $this->usual();
        $this->tell($this->dashboardRefund($purchase, 10000));
        $this->assertFigures(self::AFTER_ALL_TAKEN + [M::SHORT_OPEN => 7000], 'refunded in Stripe');
        // What the employer reads.
        $this->assertStringEndsWith(' $30.00 of credits came off your balance. $70.00 is still missing, because those credits had already been given out.',
            PurchaseStory::of($purchase->fresh())[0]['sentence']);
    }

    public function test_a_dispute_lost_then_covered(): void
    {
        $dispute = $this->dispute($this->usual(), 10000);
        $this->tellDispute($dispute);
        $this->assertFigures(self::AFTER_ALL_TAKEN + [M::SHORT_OPEN => 7000], 'opened');
        $this->lost($dispute);
        $this->assertFigures(self::AFTER_ALL_TAKEN + [M::SHORT_OPEN => 7000], 'lost');
        $this->feesEarned();
        $this->settle($dispute, 'cover', 3000);
        $this->assertFigures(self::AFTER_ALL_TAKEN + [M::SHORT_OPEN => 4000, M::SHORT_COVERED => 3000], 'part covered');
        $this->settle($dispute, 'cover', 4000);
        $this->assertFigures(self::AFTER_ALL_TAKEN + [M::SHORT_COVERED => 7000], 'covered');
    }

    public function test_a_dispute_won_before_and_after_it_was_covered(): void
    {
        $dispute = $this->dispute($purchase = $this->usual(), 10000);
        $this->tellDispute($dispute);
        $this->feesEarned();
        $this->settle($dispute, 'cover', 7000);
        $this->won($dispute);
        $back = [M::BOUGHT => 10000, M::GIVEN => 7000, M::SPENT => 5000, M::WITH_EMPLOYEES => 2000, M::NOT_GIVEN => 3000];
        $this->assertFigures($back, 'won after Cover');

        $again = $this->dispute($this->buy(4000), 4000);
        $this->tellDispute($again);
        $this->won($again);
        $this->assertFigures([M::BOUGHT => 14000, M::NOT_GIVEN => 7000] + $back, 'won with nothing missing');
        $this->assertSame('Dispute settled in your favor', PurchaseStory::of($purchase->fresh())[0]['label']);
    }

    public function test_a_shortfall_collected_and_then_won(): void
    {
        $dispute = $this->dispute($this->usual(), 10000);
        $this->tellDispute($dispute);
        $this->buy(10000);
        $this->settle($dispute, 'collect', 7000);
        $this->assertFigures([M::BOUGHT => 20000, M::NOT_GIVEN => 3000, M::SHORT_COLLECTED => 7000] + self::AFTER_ALL_TAKEN, 'collected');
        $this->won($dispute);
        $this->assertFigures([M::BOUGHT => 20000, M::GIVEN => 7000, M::SPENT => 5000, M::WITH_EMPLOYEES => 2000, M::NOT_GIVEN => 13000, M::SHORT_COLLECTED => 7000], 'won after Collect');
    }

    public function test_a_payout_reversed_in_stripe_is_owed_again_then_paid_again(): void
    {
        $this->buy(10000);
        $this->give(7000);
        $before = M::shop($this->farragut())->payouts();
        $payout = $this->spend(5000)->stripePayout;
        $paid = fn () => [M::shop($this->farragut())->payouts()[M::PAID_TO_SHOPS] - $before[M::PAID_TO_SHOPS], M::shop($this->farragut())->payouts()[M::OWED_TO_SHOPS] - $before[M::OWED_TO_SHOPS]];
        $this->assertSame([5000, 0], $paid());

        $this->travel(1)->minutes();
        $this->stripe->reverseTransfer($payout->stripe_transfer_id, ['amount' => 5000], 'fake-dashboard-1');
        $this->postWebhook($this->reversedEvent($payout))->assertOk();
        $this->assertSame([0, 5000], $paid());
        $this->assertSame([], AddingUp::problems(), 'reversed');

        app(PayAgain::class)->pay($payout->fresh(), 5000, 'Example reason (synthetic).', $this->admin(), (string) Str::uuid());
        $this->assertSame([5000, 0], $paid());
        $this->assertSame([], AddingUp::problems(), 'paid again');
    }

    public function test_a_shop_refund_and_an_employer_refund(): void
    {
        $purchase = $this->usual();
        $request = $this->askForRefund($this->acme);
        $this->approve($request, 2000);
        $credits = M::employer($this->acme)->credits();
        $this->assertSame(2000, $credits[M::REFUNDED] + $credits[M::REFUND_ON_ITS_WAY]);
        $this->assertSame(1000, $credits[M::NOT_GIVEN]);
        $this->assertSame([], AddingUp::problems());

        // The shop refunds $5.78 in the demo data: it comes off spending, never off "Refunded to the employer".
        $meridian = M::employer(Employer::orderBy('id')->firstOrFail());
        $this->assertGreaterThan(0, $meridian->refundedByShopsCents());
        $this->assertSame(0, $meridian->credits()[M::REFUNDED]);
    }

    public function test_reports_check_names_the_sum_that_fails_and_by_how_much(): void
    {
        $this->artisan('reports:check')->expectsOutputToContain('Everything adds up.')->assertSuccessful();

        // A fault nothing in the app can make: a line changed behind its back.
        $this->usual();
        DB::table('credit_ledger_entries')->where('type', E::TYPE_REDEMPTION)->where('id', '>', $this->firstLine)->update(['amount_cents' => -4000]);
        $rows = DB::table('credit_ledger_entries')->count();
        $this->artisan('reports:check')
            ->expectsOutputToContain('Employer #'.$this->acme->id.': the "Credits bought" sum is off by $10.00.')
            ->assertFailed();
        $this->assertSame($rows, DB::table('credit_ledger_entries')->count());
    }
}
