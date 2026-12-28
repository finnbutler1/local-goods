<?php

namespace Tests\Feature;

use App\Models\CreditLedgerEntry as E;
use App\Models\MerchantPayout;
use App\Services\Corrections\CorrectionDecisions;
use App\Services\Corrections\CorrectionLimits;
use App\Services\Solvency\LedgerTranches;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/** The database takes a one-time ledger line, a transfer id or a send key only once (ADR 0057), on SQLite and MySQL. */
class OneTimeLinesTest extends TestCase
{
    use MakesCorrections;
    use RefreshDatabase;
    use SeedsOnAFixedDate;

    /** Which record each one-time type belongs to, as the migration's once_ref says it. A new one needs its own migration. */
    private const ONE_TIME = [
        'redemption_id' => [E::TYPE_REDEMPTION, E::TYPE_MERCHANT_EARNED, E::TYPE_MERCHANT_FEE, E::TYPE_PLATFORM_MERCHANT_FEE,
            E::TYPE_REVIEW_APPROVED, E::TYPE_REVIEW_REJECTED, E::TYPE_REVIEW_DENIED_TO_EMPLOYER],
        'merchant_payout_id' => [E::TYPE_PAYOUT],
        'credit_purchase_id' => [E::TYPE_PURCHASE, E::TYPE_PLATFORM_FEE, E::TYPE_EMPLOYER_PLATFORM_FEE],
        'credit_allocation_id' => [E::TYPE_ALLOCATION_OUT, E::TYPE_ALLOWANCE],
        'operating_sweep_id' => [E::TYPE_OPERATING_SWEEP, E::TYPE_OPERATING_SWEEP_RETURNED],
        'bid_program_fee_payment_id' => [E::TYPE_BID_PROGRAM_FEE],
    ];

    private const LINKS = ['redemption_id', 'merchant_payout_id', 'credit_purchase_id', 'credit_allocation_id', 'operating_sweep_id', 'bid_program_fee_payment_id'];

    /** Writes the line straight into the table, past every check in the app. */
    private function line(string $type, array $links): void
    {
        DB::table('credit_ledger_entries')->insert(['platform' => true, 'amount_cents' => 0, 'type' => $type, 'description' => 'Example', 'created_at' => now()] + $links);
    }

    private function refused(callable $write): bool
    {
        try {
            DB::transaction($write);

            return false;
        } catch (UniqueConstraintViolationException) {
            return true;
        }
    }

    /** Each type the ledger knows: refused a second time for its own record exactly when it is on the one-time list. */
    public function test_a_one_time_line_is_taken_once_for_its_record_and_every_other_type_may_repeat(): void
    {
        $this->assertSame([], array_diff(array_merge(...array_values(self::ONE_TIME)), array_keys(LedgerTranches::ACCOUNT_OF_TYPE)));

        Schema::withoutForeignKeyConstraints(function () {
            // The records are made up. SQLite can't switch the links off inside a test's transaction, only check them at its end.
            DB::getDriverName() === 'sqlite' && DB::statement('PRAGMA defer_foreign_keys = ON');
            $links = array_combine(self::LINKS, range(900001, 900000 + count(self::LINKS)));
            foreach (array_keys(LedgerTranches::ACCOUNT_OF_TYPE) as $type) {
                $record = array_find_key(self::ONE_TIME, fn (array $types) => in_array($type, $types, true));
                $this->line($type, $links);
                $this->assertSame($record !== null, $this->refused(fn () => $this->line($type, $links)), "{$type} a second time");

                if ($record !== null) {
                    $this->assertFalse($this->refused(fn () => $this->line($type, [$record => 910000] + $links)), "{$type} for another record");
                    $this->assertTrue($this->refused(fn () => $this->line($type, [$record => 910000])), "{$type}: only its own record counts");
                }
                // Lines with no record, as in the oldest data, are never compared.
                $this->line($type, []);
                $this->assertFalse($this->refused(fn () => $this->line($type, [])), "{$type} with no record");
            }
            DB::table('credit_ledger_entries')->where('description', 'Example')->delete();
        });
    }

    public function test_a_payout_never_shares_its_transfer_id_or_its_key(): void
    {
        $this->seedOnAFixedDate();
        $this->seed();
        $merchant = $this->farragut();
        $payout = fn (array $more) => fn () => MerchantPayout::create(['merchant_id' => $merchant->id, 'amount_cents' => 100, 'status' => MerchantPayout::STATUS_OWED] + $more);

        foreach (['stripe_transfer_id' => 'tr_example_1', 'idempotency_key' => 'lg-transfer-example-r1-1-0'] as $column => $value) {
            $this->assertFalse($this->refused($payout([$column => $value])));
            $this->assertTrue($this->refused($payout([$column => $value])), $column);
        }
        $this->assertFalse($this->refused($payout([])));
        $this->assertFalse($this->refused($payout([])), 'Payouts with neither yet are not compared');
    }

    public function test_two_partial_refunds_of_one_sale_still_work(): void
    {
        $this->seedOnAFixedDate();
        $this->seed();
        $redemption = $this->cleared(1000);
        foreach ([300, 700] as $cents) {
            app(CorrectionDecisions::class)->approveRedemptionRefund($this->refundRequest($redemption), $this->admin(), 'Part of it.', amountCents: $cents);
        }

        $this->assertSame([300, 700], E::where('redemption_id', $redemption->id)->where('type', E::TYPE_REFUND)->orderBy('id')->pluck('amount_cents')->all());
        $this->assertSame(0, CorrectionLimits::redemptionLeftCents($redemption->fresh()));
    }
}
