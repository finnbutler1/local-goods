<?php

namespace Tests\Feature;

use App\Models\CreditLedgerEntry;
use App\Models\StripeMovement;
use App\Services\Payments\RecordFromStripe;
use App\Services\Solvency\SolvencyCheck;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Attributes\OnlyOnMysql;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * A refund made in the Stripe Dashboard while another request changes the
 * same employer's money, on two real MySQL connections (ADR 0051): what the
 * other one committed just before our lock is seen, so nothing is booked
 * twice and no balance goes below zero. Runs only in the MySQL CI job (and
 * locally on mysql@8.4).
 */
#[OnlyOnMysql]
class MysqlDashboardRefundRaceTest extends TestCase
{
    use DatabaseMigrations;
    use MakesCorrections;
    use MakesDashboardRefunds;
    use SeedsOnAFixedDate;
    use UsesFakeStripe;

    private bool $ran = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Two connections are only checked against MySQL.');
        }

        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        config(['database.connections.mysql_other' => config('database.connections.mysql')]);
        $this->fakeStripe();
        $this->newEmployer();
    }

    protected function tearDown(): void
    {
        DB::purge('mysql_other');
        parent::tearDown();
    }

    public function test_a_refund_booked_by_another_request_before_our_lock_is_not_booked_again(): void
    {
        $purchase = $this->buy(10000);
        $refund = $this->dashboardRefund($purchase, 4000);
        $this->beforeOurLock(fn ($other) => $this->bookedElsewhere($other, $purchase->id, $refund, 4000, 4000));

        $outcome = $this->tell($refund);

        $this->assertTrue($this->ran, 'The other request never ran');
        $this->assertSame('dashboard refund already recorded: '.$refund, $outcome);
        $this->assertSame([1, 6000], [StripeMovement::count(), $this->acme->balanceCents()]);
    }

    public function test_credits_given_out_just_before_our_lock_are_not_taken_back(): void
    {
        $refund = $this->dashboardRefund($this->buy(10000), 10000);
        $employee = $this->employee();
        $this->beforeOurLock(function ($other) use ($employee) {
            foreach ([['employer_id' => $this->acme->id, 'type' => 'allocation_out', 'amount_cents' => -7000], ['employee_id' => $employee->id, 'type' => 'allowance', 'amount_cents' => 7000]] as $line) {
                $other->table('credit_ledger_entries')->insert($line + ['description' => 'Synthetic', 'created_at' => now()]);
            }
        });

        $this->tell($refund);

        $this->assertTrue($this->ran, 'The other request never ran');
        $this->assertSame([0, 7000, 7000], [$this->acme->balanceCents(), $employee->balanceCents(), $this->openCents()]);
        $this->assertSame([], app(SolvencyCheck::class)->now()->negativeAccounts);
    }

    /** "Record from Stripe" pressed at the moment the webhook arrives after all. */
    public function test_record_from_stripe_books_nothing_when_the_webhook_did_just_before_our_lock(): void
    {
        $purchase = $this->buy(10000);
        $refund = $this->dashboardRefund($purchase, 4000);
        $this->beforeOurLock(fn ($other) => $this->bookedElsewhere($other, $purchase->id, $refund, 4000, 4000));

        $this->assertRefused(fn () => app(RecordFromStripe::class)->record($purchase->stripe_payment_intent_id, $refund.'=4000', $this->admin()), 'This is already in the ledger.');

        $this->assertTrue($this->ran, 'The other request never ran');
        $this->assertSame([1, 6000], [StripeMovement::count(), $this->acme->balanceCents()]);
    }

    /** The other request took a refund of the whole payment, so a dispute of it has nothing left to take from this employer. */
    public function test_a_dispute_sees_a_refund_booked_just_before_its_lock(): void
    {
        $purchase = $this->buy(10000);
        $this->buy(5000);
        $dispute = $this->dispute($purchase, 10000);
        $this->beforeOurLock(fn ($other) => $this->bookedElsewhere($other, $purchase->id, 're_test_other', 10000, 10000));

        $outcome = $this->tellDispute($dispute);

        $this->assertTrue($this->ran, 'The other request never ran');
        $this->assertSame('dispute recorded: '.$dispute.' $100.00, $100.00 of it an open shortfall', $outcome);
        $this->assertSame([5000, 10000], [$this->acme->balanceCents(), $this->openCents()], 'Its other purchase is untouched');
    }

    public function test_a_gift_sees_a_shortfall_recorded_just_before_its_lock(): void
    {
        $purchase = $this->buy(10000);
        $this->buy(5000);
        $lines = CreditLedgerEntry::count();
        // $60.00 could not be taken, although there are credits left to give.
        $this->beforeOurLock(fn ($other) => $this->bookedElsewhere($other, $purchase->id, 're_test_other', 10000, 4000));

        try {
            $this->give(100);
            $this->fail('The gift went out while the employer had an open shortfall.');
        } catch (InvalidArgumentException $e) {
            $this->assertTrue($this->ran, 'The other request never ran');
            $this->assertStringContainsString('$60.00 of it could not', $e->getMessage());
        }
        $this->assertSame($lines + 1, CreditLedgerEntry::count(), 'Only the other request\'s line');
    }

    /** Commits on the other connection once, just before our transaction locks the employer. */
    private function beforeOurLock(callable $work): void
    {
        DB::connection()->beforeExecuting(function ($sql) use ($work) {
            if (! $this->ran && str_contains($sql, '`employers`') && str_contains($sql, 'for update')) {
                $this->ran = true;
                $work(DB::connection('mysql_other'));
            }
        });
    }

    private function bookedElsewhere($other, int $purchaseId, string $refund, int $cents, int $taken): void
    {
        $change = $other->table('stripe_changes')->insertGetId(['kind' => 'refund', 'stripe_id' => $refund, 'stripe_parent_id' => 'pi_test_ex'.$purchaseId, 'credit_purchase_id' => $purchaseId,
            'amount_cents' => $cents, 'currency' => 'usd', 'status' => 'succeeded', 'state' => 'recorded', 'read_at_ms' => 1]);
        $movement = $other->table('stripe_movements')->insertGetId(['stripe_change_id' => $change, 'balance_transaction_id' => 'txn_'.$refund, 'type' => 'refund',
            'amount_cents' => -$cents, 'recorded_via' => 'webhook', 'created_at' => now()]);
        $other->table('credit_ledger_entries')->insert(['employer_id' => $this->acme->id, 'type' => 'stripe_credits_taken', 'amount_cents' => -$taken,
            'credit_purchase_id' => $purchaseId, 'stripe_movement_id' => $movement, 'description' => 'Synthetic', 'created_at' => now()]);
    }
}
