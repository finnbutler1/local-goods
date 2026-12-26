<?php

namespace Tests\Feature;

use App\Models\CreditLedgerEntry;
use App\Models\MerchantPayout;
use App\Models\MoneyCheck;
use App\Models\StripeMovement;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\OnlyOnMysql;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * Two requests booking the same Stripe movement at once, on two real MySQL
 * connections (ADR 0051): one is booked, with one ledger line, and the other
 * leaves nothing behind. Runs only in the MySQL CI job (and locally on mysql@8.4).
 */
#[OnlyOnMysql]
class MysqlStripeMovementRaceTest extends TestCase
{
    use DatabaseMigrations;
    use MakesCorrections;
    use MakesStripeChanges;
    use SeedsOnAFixedDate;
    use UsesFakeStripe;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Two connections are only checked against MySQL.');
        }

        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        config(['database.connections.mysql_other' => config('database.connections.mysql')]);
        DB::connection('mysql_other')->statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        DB::purge('mysql_other');
        parent::tearDown();
    }

    public function test_one_movement_from_two_connections_is_booked_once(): void
    {
        $change = $this->stripeChange();
        $row = ['stripe_change_id' => $change->id, 'balance_transaction_id' => 'txn_fake_Race', 'type' => 'refund', 'amount_cents' => -10000, 'recorded_via' => 'webhook', 'created_at' => now()];
        $lines = CreditLedgerEntry::count();
        $other = DB::connection('mysql_other');
        $waited = false;

        DB::transaction(function () use ($row, $other, &$waited) {
            $this->ledgerLineFor(StripeMovement::create($row));
            // Ours isn't committed: the other request must wait for it, not book its own copy.
            try {
                $other->table('stripe_movements')->insert($row);
            } catch (\Throwable $e) {
                $waited = str_contains($e->getMessage(), 'Lock wait timeout');
            }
        });
        $this->assertTrue($waited, 'The other connection never waited for ours');

        try {
            $other->transaction(function () use ($other, $row, $change) {
                // Written first, so the refusal has something to undo.
                $other->table('credit_ledger_entries')->insert(['employer_id' => $change->creditPurchase->employer_id, 'type' => 'employer_refunded', 'amount_cents' => 0, 'description' => 'Synthetic', 'created_at' => now()]);
                $other->table('stripe_movements')->insert($row);
            });
            $this->fail('The same movement was booked twice.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame([1, $lines + 1], [StripeMovement::count(), CreditLedgerEntry::count()]);
        }
    }

    /**
     * Two transfer.reversed events for the same reversal at once: the other
     * request books it after we read Stripe and just before our lock. What we
     * read next must include it, or the shop would be owed it twice.
     */
    public function test_a_reversal_booked_by_another_request_before_our_lock_is_not_booked_again(): void
    {
        $this->fakeStripe();
        $this->stripePurchase(50000);
        $this->onboard();
        $payout = MerchantPayout::where('redemption_id', $this->cleared(1250)->id)->sole();
        $reversal = $this->stripe->reverseTransfer($payout->stripe_transfer_id, ['amount' => 500], 'fake-dashboard-race');
        $other = DB::connection('mysql_other');
        $ran = false;

        DB::connection()->beforeExecuting(function ($sql) use (&$ran, $other, $payout, $reversal) {
            if ($ran || ! str_contains($sql, 'merchant_payouts') || ! str_contains($sql, 'for update')) {
                return;
            }
            $ran = true;
            $change = $other->table('stripe_changes')->insertGetId(['kind' => 'transfer_reversal', 'stripe_id' => $reversal['id'], 'stripe_parent_id' => $payout->stripe_transfer_id,
                'merchant_payout_id' => $payout->id, 'amount_cents' => 500, 'currency' => 'usd', 'status' => 'succeeded', 'state' => 'recorded', 'read_at_ms' => 1]);
            $movement = $other->table('stripe_movements')->insertGetId(['stripe_change_id' => $change, 'balance_transaction_id' => $reversal['balance_transaction'],
                'type' => 'transfer_reversal', 'amount_cents' => 500, 'recorded_via' => 'webhook', 'created_at' => now()]);
            $other->table('credit_ledger_entries')->insert(['merchant_id' => $payout->merchant_id, 'type' => 'payout_reversed', 'amount_cents' => 500,
                'merchant_payout_id' => $payout->id, 'stripe_movement_id' => $movement, 'description' => 'Synthetic', 'created_at' => now()]);
            $other->table('merchant_payouts')->where('id', $payout->id)->update(['reversed_at' => now()]);
        });

        $response = $this->postWebhook($this->reversedEvent($payout));

        $this->assertTrue($ran, 'The other request never ran');
        $response->assertOk()->assertJsonPath('outcome', 'reversal already recorded: '.$reversal['id']);
        $this->assertSame([1, 500], [$payout->reversalLines()->count(), $payout->fresh()->reversedCents()]);
    }

    public function test_only_one_server_can_restart_a_failed_check(): void
    {
        MoneyCheck::start()->fail('Example error');
        $ran = false;
        // The other server claims it after we read the row and before our update.
        DB::listen(function ($query) use (&$ran) {
            if (! $ran && $query->connectionName === 'mysql' && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'money_checks')) {
                $ran = true;
                DB::connection('mysql_other')->table('money_checks')->update(['status' => 'running', 'attempts' => 2, 'started_at' => now()]);
            }
        });

        $this->assertNull(MoneyCheck::start());
        $this->assertTrue($ran, 'The other claim never ran');
        $this->assertSame(2, MoneyCheck::sole()->attempts);
    }
}
