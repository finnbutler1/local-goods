<?php

namespace Tests\Feature;

use App\Models\CreditPurchase;
use App\Models\MerchantPayout;
use App\Services\CreditLedger;
use App\Services\Payments\StripeFunding;
use App\Services\Solvency\SolvencyGuard;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\OnlyOnMysql;
use Tests\Concerns\BlocksPayments;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * Matching waiting sales to Stripe money (ADR 0051) while something else uses
 * the same money: it commits on a second connection just before our purchase
 * lock, and the match must see it. Runs only in the MySQL CI job.
 */
#[OnlyOnMysql]
class MysqlWaitingSalesRaceTest extends TestCase
{
    use BlocksPayments;
    use DatabaseMigrations;
    use MakesCorrections;
    use MakesDashboardRefunds;
    use SeedsOnAFixedDate;
    use UsesFakeStripe;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Locks are only checked against MySQL.');
        }
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->fakeStripe();
        $this->onboard();
        $this->newEmployer();
        config(['database.connections.mysql_other' => config('database.connections.mysql')]);
    }

    protected function tearDown(): void
    {
        DB::purge('mysql_other');
        parent::tearDown();
    }

    public function test_money_just_used_elsewhere_is_not_matched_again(): void
    {
        [$purchase, $payout] = $this->waitingWithNewMoney();
        // Read now: a read inside the hook would set our own transaction's snapshot too early.
        $merchantId = $this->farragut()->id;
        $done = $this->justBeforeTheLock('credit_purchases', fn ($other) => $other->table('merchant_payouts')->insert(['merchant_id' => $merchantId, 'amount_cents' => 3000,
            'fee_cents' => 0, 'status' => 'owed', 'credit_purchase_id' => $purchase->id, 'transfer_group' => $purchase->reference, 'created_at' => now(), 'updated_at' => now()]));

        app(StripeFunding::class)->fundWaiting($this->acme->id);

        $this->assertTrue($done(), 'the competing sale never ran');
        $this->assertSame([MerchantPayout::STATUS_UNFUNDED, 0], [$payout->fresh()->status, $purchase->fresh()->unclaimedCents()]);
    }

    public function test_two_matches_at_once_use_the_money_once(): void
    {
        [$purchase, $payout] = $this->waitingWithNewMoney();
        $done = $this->justBeforeTheLock('credit_purchases', fn ($other) => $other->table('merchant_payouts')->where('id', $payout->id)
            ->update(['status' => 'owed', 'credit_purchase_id' => $purchase->id, 'transfer_group' => $purchase->reference]));

        $this->assertSame([], app(StripeFunding::class)->fundWaiting($this->acme->id), 'The other one matched it');

        $this->assertTrue($done(), 'the other match never ran');
        $this->assertSame([MerchantPayout::STATUS_OWED, 0], [$payout->fresh()->status, $purchase->fresh()->unclaimedCents()]);
    }

    /** @return array{0: CreditPurchase, 1: MerchantPayout} $30.00 waiting, and $30.00 of new Stripe money not matched yet */
    private function waitingWithNewMoney(): array
    {
        app(SolvencyGuard::class)->paused(fn () => app(CreditLedger::class)->purchase($this->acme, 3000, 'SIM-1'));
        $this->blockPayments();
        $this->give(3000);
        $sale = $this->spend(3000);
        $this->unblockPayments();
        [$purchase, $intent] = $this->unpaid(3000);
        app(CreditLedger::class)->markPurchasePaidByStripe($purchase, $intent['id'], $intent['latest_charge'], 3000, 'usd');

        return [$purchase->fresh(), $sale->stripePayout];
    }

    private function justBeforeTheLock(string $table, callable $other): callable
    {
        $done = false;
        DB::beforeExecuting(function (string $sql) use (&$done, $table, $other) {
            if ($done || ! str_contains($sql, "from `{$table}`") || ! str_contains($sql, 'for update')) {
                return;
            }
            $done = true;
            DB::connection('mysql_other')->statement('SET FOREIGN_KEY_CHECKS=0');
            DB::connection('mysql_other')->transaction($other);
        });

        return function () use (&$done) {
            return $done;
        };
    }
}
