<?php

namespace Tests\Feature;

use App\Models\CreditLedgerEntry;
use App\Models\MoneyCheck;
use App\Models\StripeMovement;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * Two requests booking the same Stripe movement at once, on two real MySQL
 * connections (ADR 0051): one is booked, with one ledger line, and the other
 * leaves nothing behind. Runs only in the MySQL CI job (and locally on mysql@8.4).
 */
class MysqlStripeMovementRaceTest extends TestCase
{
    use DatabaseMigrations;
    use MakesStripeChanges;
    use SeedsOnAFixedDate;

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
