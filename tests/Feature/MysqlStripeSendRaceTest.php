<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Correction;
use App\Models\CorrectionAction;
use App\Models\CreditLedgerEntry;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\OperatingSweep;
use App\Services\Corrections\CorrectionDecisions;
use App\Services\Corrections\CorrectionProcessor;
use App\Services\Payments\MerchantPayouts;
use App\Services\Payments\OperatingAccountSetup;
use App\Services\Payments\OperatingSweeps;
use Closure;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\OnlyOnMysql;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * Two requests sending the same money at once, on two real MySQL
 * connections (ADR 0048). For each sender: the second arrives while the
 * first is waiting for Stripe, and the second's claim is committed just
 * before the first takes its row lock. Runs only in the MySQL CI job (and
 * the local mysql@8.4 run).
 */
#[OnlyOnMysql]
class MysqlStripeSendRaceTest extends TestCase
{
    use DatabaseMigrations;
    use MakesCorrections;
    use SeedsOnAFixedDate;
    use UsesFakeStripe;

    private const EARNED = 160;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Two connections are only checked against MySQL.');
        }

        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->withoutSeededCorrections();
        $this->fakeStripe();
        config(['database.connections.mysql_other' => config('database.connections.mysql')]);
        DB::connection('mysql_other')->statement('SET SESSION innodb_lock_wait_timeout = 2');
    }

    protected function tearDown(): void
    {
        DB::purge('mysql_other');
        parent::tearDown();
    }

    public function test_a_payout_sent_from_two_connections_goes_once(): void
    {
        $ran = $this->whileStripeIsWorking(fn () => $this->assertSame(1, app(MerchantPayouts::class)->send(Merchant::findOrFail($this->farragut()->id))['waiting']));

        $payout = $this->payout();

        $this->assertTrue($ran(), 'the other request never ran');
        $this->assertSame(MerchantPayout::STATUS_SENT, $payout->fresh()->status);
        $this->assertCount(1, $this->stripe->transfers);
        $this->assertSame(-1250, (int) CreditLedgerEntry::where('merchant_payout_id', $payout->id)->sum('amount_cents'));
    }

    public function test_a_payout_claimed_by_another_connection_just_before_our_lock_is_left_to_it(): void
    {
        $this->stripe->transferFailures = [['Could not reach Stripe.', false]];
        $payout = $this->payout();
        $ran = $this->claimedElsewhereBeforeOurLock('merchant_payouts', $payout->id);

        $result = app(MerchantPayouts::class)->send($this->farragut());

        $this->assertTrue($ran(), 'the other claim never ran');
        $this->assertSame(1, $result['waiting']);
        $this->assertCount(1, $this->stripe->callsOf('transfer'), 'Only the first try');
    }

    public function test_a_sweep_sent_from_two_connections_goes_once_and_stays_in_the_ledger(): void
    {
        $this->readyToSweep();
        $ran = $this->whileStripeIsWorking(fn () => app(OperatingSweeps::class)->send(OperatingSweep::sole()));

        $sweep = $this->sweep();

        $this->assertTrue($ran(), 'the other request never ran');
        $this->assertSame(OperatingSweep::STATUS_SENT, $sweep->status);
        $this->assertCount(1, $this->stripe->transfers);
        $this->assertSame(-self::EARNED, (int) $sweep->ledgerEntries()->sum('amount_cents'));
    }

    public function test_a_sweep_claimed_by_another_connection_just_before_our_lock_is_left_to_it(): void
    {
        $this->readyToSweep();
        $this->stripe->transferFailures = [['Could not reach Stripe.', false]];
        $sweep = $this->sweep();
        $ran = $this->claimedElsewhereBeforeOurLock('operating_sweeps', $sweep->id);

        app(OperatingSweeps::class)->send($sweep);

        $this->assertTrue($ran(), 'the other claim never ran');
        $this->assertCount(1, $this->stripe->callsOf('transfer'), 'Only the first try');
    }

    public function test_a_card_refund_sent_from_two_connections_goes_once(): void
    {
        $this->stripePurchase(20000, 'ch_test_R');
        $ran = $this->whileStripeIsWorking(fn () => app(CorrectionProcessor::class)->run(Correction::sole()));

        $correction = $this->cardRefund();

        $this->assertTrue($ran(), 'the other request never ran');
        app(CorrectionProcessor::class)->run($correction->fresh());
        $this->assertCount(1, $this->stripe->refunds);
        $this->assertSame($this->stripe->refunds[0]['id'], $correction->actions()->sole()->stripe_id);
    }

    public function test_a_card_refund_claimed_or_closed_by_another_connection_just_before_our_lock_is_not_sent(): void
    {
        $this->stripePurchase(20000, 'ch_test_R');
        $this->stripe->refundFailures = [['Could not reach Stripe.', false]];
        $correction = $this->cardRefund();
        $action = $correction->actions()->sole();

        $ran = $this->claimedElsewhereBeforeOurLock('correction_actions', $action->id);
        app(CorrectionProcessor::class)->run($correction->fresh());
        $this->assertTrue($ran(), 'the other claim never ran');
        $this->assertCount(1, $this->stripe->callsOf('refund'), 'Only the first try');

        // Clearly refused, then closed elsewhere (its credits released) just as Retry is pressed.
        $action->fresh()->update(['status' => CorrectionAction::STATUS_FAILED, 'failure_reason' => 'Refused (example).']);
        $correction->fresh()->update(['status' => Correction::STATUS_FAILED]);
        $ran = $this->beforeOurLock('correction_actions', fn ($other) => $other->table('corrections')->where('id', $correction->id)->update(['status' => Correction::STATUS_CLOSED]));
        app(CorrectionProcessor::class)->run($correction->fresh());
        $this->assertTrue($ran(), 'the close never ran');
        $this->assertCount(1, $this->stripe->callsOf('refund'));
    }

    public function test_a_refund_reversal_sent_from_two_connections_goes_once(): void
    {
        $payout = $this->payout();
        $ran = $this->whileStripeIsWorking(fn () => app(CorrectionProcessor::class)->run(Correction::sole()));

        $correction = app(CorrectionDecisions::class)->approveRedemptionRefund($this->refundRequest($payout->redemption), $this->admin(), 'Refund part.', amountCents: 400);

        $this->assertTrue($ran(), 'the other request never ran');
        app(CorrectionProcessor::class)->run($correction->fresh());
        $this->assertSame(400, $this->stripe->transfer($payout->stripe_transfer_id)['amount_reversed']);
    }

    /**
     * Runs $request on the second connection while the next Stripe call is
     * under way. It only sees what the first request has committed, and waits
     * (then fails) if the first still holds a lock.
     */
    private function whileStripeIsWorking(Closure $request): Closure
    {
        $ran = false;
        $this->stripe->beforeAnswer = function () use ($request, &$ran) {
            DB::setDefaultConnection('mysql_other');
            try {
                $request();
                $ran = true;
            } finally {
                DB::setDefaultConnection('mysql');
            }
        };

        return function () use (&$ran) {
            return $ran;
        };
    }

    /** Another request claims the row, as the app does: no reason, claimed now. */
    private function claimedElsewhereBeforeOurLock(string $table, int $id): Closure
    {
        return $this->beforeOurLock($table, fn ($other) => $other->table($table)->where('id', $id)->update(['failure_reason' => null, 'updated_at' => now()]));
    }

    private function beforeOurLock(string $table, Closure $change): Closure
    {
        $done = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$done, $table, $change) {
            if (! $done && str_contains($sql, "from `{$table}`") && str_contains($sql, 'for update')) {
                $done = true;
                $change(DB::connection('mysql_other'));
            }
        });

        return function () use (&$done) {
            return $done;
        };
    }

    private function payout(): MerchantPayout
    {
        if (! $this->farragut()->isStripeOnboarded()) {
            $this->stripePurchase();
            $this->onboard();
        }

        return MerchantPayout::where('redemption_id', $this->cleared(1250)->id)->sole();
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

    private function cardRefund(): Correction
    {
        $employer = Employer::firstOrFail();

        return app(CorrectionDecisions::class)->approveEmployerRefund(Correction::create(['type' => Correction::TYPE_EMPLOYER_REFUND, 'status' => Correction::STATUS_REQUESTED,
            'open_key' => 'employer:'.$employer->id, 'requested_by_role' => Role::EmployerAdmin->value, 'reason_category' => 'other', 'employer_id' => $employer->id]), $this->admin(), 'Refund.', 5000);
    }
}
