<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Correction;
use App\Models\CreditLedgerEntry;
use App\Models\Employer;
use App\Models\MerchantPayout;
use App\Models\OperatingSweep;
use App\Models\SolvencyCheckRun;
use App\Services\Corrections\CorrectionDecisions;
use App\Services\Payments\OperatingAccountSetup;
use App\Services\Payments\OperatingSweeps;
use App\Services\Payments\StripeReconciliation;
use App\Services\Solvency\SolvencyCheck;
use App\Support\StripeEnvironment;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * If money ever were sent twice (ADR 0048), the solvency check and
 * reconciliation say so. Each test puts a second one at Stripe by hand.
 */
class StripeDoubleSendDetectionTest extends TestCase
{
    use MakesCorrections;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use UsesFakeStripe;

    private const EARNED = 160;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->withoutSeededCorrections();
        $this->fakeStripe();
    }

    public function test_a_second_payout_transfer_fails_the_full_check_and_is_named_until_it_is_reversed(): void
    {
        $this->stripePurchase();
        $this->onboard();
        $payout = MerchantPayout::where('redemption_id', $this->cleared(1250)->id)->sole();
        $extra = $this->again($this->stripe->transfers[0], 'lg_payout_key', 'tr_test_extra');
        $lines = CreditLedgerEntry::count();

        $this->postWebhook($this->stripeEvent('transfer.created', $extra))->assertOk()->assertJson(['outcome' => 'double transfer: tr_test_extra']);

        $this->assertSame($lines, CreditLedgerEntry::count(), 'Never written to the ledger');
        $this->assertSame([MerchantPayout::STATUS_SENT, $this->stripe->transfers[0]['id']], [$payout->fresh()->status, $payout->fresh()->stripe_transfer_id]);
        $this->assertContains('Stripe made a second transfer (tr_test_extra) for money already sent. See Reconciliation.', app(SolvencyCheck::class)->history()->mismatches);
        $this->assertFalse((bool) SolvencyCheckRun::latest('id')->first()->passed, 'Shown on Where the money is at once');
        $this->assertNotEmpty($this->mismatches('a second $12.50 transfer (tr_test_extra) to Farragut Grind for a sale already paid by '.$payout->stripe_transfer_id));

        // A person reverses the second one in Stripe: back in step, and the real payout is untouched.
        $this->stripe->transfers[1] = ['amount_reversed' => 1250, 'reversed' => true] + $this->stripe->transfers[1];
        $this->postWebhook($this->stripeEvent('transfer.reversed', $this->stripe->transfers[1]))->assertOk()->assertJson(['outcome' => 'double transfer reversed: tr_test_extra']);

        $this->assertSame(MerchantPayout::STATUS_SENT, $payout->fresh()->status);
        $this->assertTrue(app(SolvencyCheck::class)->history()->passed());
        $this->assertSame([], $this->mismatches('tr_test_extra'));
        $this->assertSame([], $this->mismatches('Transfers: the ledger counts'));
    }

    public function test_a_sweep_the_ledger_says_came_back_but_stripe_sent_fails_both_checks_and_blocks_sweeping(): void
    {
        $this->readyToSweep();
        $this->stripe->transferFailures = [['Stripe refused the request (example).', true]];
        $sweep = $this->sweep();
        $this->assertSame(OperatingSweep::STATUS_FAILED, $sweep->status);
        $this->assertTrue(app(SolvencyCheck::class)->now()->passes());

        $transfer = $this->stripe->transfers[] = ['id' => 'tr_test_after', 'object' => 'transfer', 'amount' => self::EARNED, 'created' => time(), 'reversed' => false,
            'transfer_group' => 'lg-sweep-'.$sweep->id, 'destination' => array_key_last($this->stripe->accounts),
            'metadata' => ['lg_sweep_key' => $sweep->idempotency_key] + StripeEnvironment::tag()];
        $this->postWebhook($this->stripeEvent('transfer.created', $transfer))->assertOk()->assertJson(['outcome' => 'double transfer: tr_test_after']);

        $line = 'Sweep #'.$sweep->id.' to Local Goods Operating moved $1.60 but its ledger lines say $0.00.';
        $this->assertFalse(app(SolvencyCheck::class)->now()->passes(), 'The quick check');
        $this->assertContains($line, app(SolvencyCheck::class)->history()->mismatches, 'The full check');
        $this->assertNotEmpty($this->mismatches($line));
        $this->assertNotEmpty($this->mismatches('Stripe made sweep transfer tr_test_after of $1.60 for sweep #'.$sweep->id.', but the ledger says that money came back'));
        try {
            $this->sweep();
            $this->fail('The same money was swept again.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('An earlier sweep and the ledger disagree', $e->getMessage());
        }

        $this->postWebhook($this->stripeEvent('transfer.reversed', ['amount_reversed' => self::EARNED, 'reversed' => true] + $transfer))->assertOk();
        $this->assertTrue(app(SolvencyCheck::class)->now()->passes());
        $this->assertTrue(app(SolvencyCheck::class)->history()->passed());
    }

    /** The state the audit made: sent in the sweep record, returned in the ledger. */
    public function test_a_sent_sweep_whose_ledger_lines_came_back_fails_the_quick_check(): void
    {
        $this->readyToSweep();
        $sweep = $this->sweep();
        $this->assertTrue(app(SolvencyCheck::class)->now()->passes());

        CreditLedgerEntry::create(['platform' => true, 'amount_cents' => self::EARNED, 'type' => CreditLedgerEntry::TYPE_OPERATING_SWEEP_RETURNED,
            'operating_sweep_id' => $sweep->id, 'description' => 'A bug']);

        $this->assertFalse(app(SolvencyCheck::class)->now()->passes());
        $this->assertStringContainsString('Sweep #'.$sweep->id, (string) app(SolvencyCheck::class)->now()->problem());
        $this->assertNotEmpty($this->mismatches('Sweep #'.$sweep->id.' to Local Goods Operating moved $1.60 but its ledger lines say $0.00.'));
    }

    public function test_a_second_transfer_for_a_sent_sweep_is_named(): void
    {
        $this->readyToSweep();
        $sweep = $this->sweep();
        $extra = $this->again($this->stripe->transfers[0], 'lg_sweep_key', 'tr_test_extra');

        $this->postWebhook($this->stripeEvent('transfer.created', $extra))->assertOk()->assertJson(['outcome' => 'double transfer: tr_test_extra']);

        $this->assertFalse(app(SolvencyCheck::class)->history()->passed());
        $this->assertNotEmpty($this->mismatches('a second $1.60 transfer (tr_test_extra) for sweep #'.$sweep->id.', already sent as '.$sweep->stripe_transfer_id));
    }

    public function test_a_second_card_refund_and_a_second_reversal_are_named(): void
    {
        $this->stripePurchase();
        $this->onboard();
        $payout = MerchantPayout::where('redemption_id', $this->cleared(1250)->id)->sole();
        app(CorrectionDecisions::class)->approveRedemptionRefund($this->refundRequest($payout->redemption), $this->admin(), 'Refund part.', amountCents: 400);
        $this->postWebhook($this->reversedEvent($payout))->assertOk();

        $employer = Employer::firstOrFail();
        app(CorrectionDecisions::class)->approveEmployerRefund(Correction::create(['type' => Correction::TYPE_EMPLOYER_REFUND, 'status' => Correction::STATUS_REQUESTED,
            'open_key' => 'employer:'.$employer->id, 'requested_by_role' => Role::EmployerAdmin->value, 'reason_category' => 'other', 'employer_id' => $employer->id]), $this->admin(), 'Refund.', 5000);
        $this->postWebhook($this->stripeEvent('refund.created', $this->stripe->refunds[0]))->assertOk();
        $this->assertSame([], $this->mismatches('a second'));

        $again = fn (array $o, string $id) => ['id' => $id, 'metadata' => ['lg_correction_key' => preg_replace('/-0$/', '-1', $o['metadata']['lg_correction_key'])] + $o['metadata']] + $o;
        $this->stripe->refunds[] = $refund = $again($this->stripe->refunds[0], 're_test_extra');
        $this->stripe->transfers[0]['reversals']['data'][] = $again($this->stripe->transfers[0]['reversals']['data'][0], 'trr_test_extra');
        $this->stripe->transfers[0]['amount_reversed'] += 400;

        $this->postWebhook($this->stripeEvent('refund.created', $refund))->assertOk()->assertJson(['outcome' => 'double refund: re_test_extra']);
        $this->assertNotEmpty($this->mismatches('a second $50.00 card refund (re_test_extra)'));
        $this->assertNotEmpty($this->mismatches('a second $4.00 reversal (trr_test_extra)'));
    }

    /** The same item at Stripe once more, under the next attempt's key. */
    private function again(array $transfer, string $keyName, string $id): array
    {
        return $this->stripe->transfers[] = ['id' => $id, 'metadata' => [$keyName => preg_replace('/-0$/', '-1', $transfer['metadata'][$keyName])] + $transfer['metadata']] + $transfer;
    }

    private function readyToSweep(): void
    {
        app(OperatingAccountSetup::class)->create('127.0.0.1');
        config(['payments.platform_fee_percent' => '2.5']);
        $this->stripePurchase(6400);
    }

    private function sweep(): OperatingSweep
    {
        return app(OperatingSweeps::class)->sweep($this->admin(), self::EARNED, 'Fees earned this week', self::EARNED);
    }

    /** @return list<string> reconciliation's mismatches that contain $text */
    private function mismatches(string $text): array
    {
        return array_values(array_filter(app(StripeReconciliation::class)->report()['mismatches'], fn ($m) => str_contains($m, $text)));
    }
}
