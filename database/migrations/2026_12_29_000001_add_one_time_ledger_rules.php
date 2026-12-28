<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The database takes a one-time line only once (ADR 0057). Runs on the live
 * RDS database, so it only adds: one worked-out column (`once_ref`, not
 * stored) and three unique rules. No existing row or column changes, and
 * older code never reads or writes the column.
 *
 * `once_ref` is the record a one-time line belongs to, and empty for every
 * type that may properly repeat (refunds, reversals, holds): an empty value
 * is never compared. A new one-time type is a new migration.
 *
 * It looks for repeats first and stops before changing anything if it finds
 * one: a person decides, nothing is removed. MySQL can't undo half of a
 * migration, so each step is skipped if it is already there.
 *
 * Never rolled back on live.
 */
return new class extends Migration
{
    private const ONCE_REF = "CASE
        WHEN type IN ('redemption', 'merchant_earned', 'merchant_fee', 'platform_merchant_fee', 'review_approved', 'review_rejected', 'review_denied_to_employer') THEN redemption_id
        WHEN type = 'payout' THEN merchant_payout_id
        WHEN type IN ('purchase', 'platform_fee', 'employer_platform_fee') THEN credit_purchase_id
        WHEN type IN ('allocation_out', 'allowance') THEN credit_allocation_id
        WHEN type IN ('operating_sweep', 'operating_sweep_returned') THEN operating_sweep_id
        WHEN type = 'bid_program_fee' THEN bid_program_fee_payment_id
    END";

    public function up(): void
    {
        $this->stopOnRepeats();

        if (! Schema::hasColumn('credit_ledger_entries', 'once_ref')) {
            Schema::table('credit_ledger_entries', fn (Blueprint $table) => $table->unsignedBigInteger('once_ref')->nullable()->virtualAs(self::ONCE_REF));
        }
        $this->addUnique('credit_ledger_entries', ['type', 'once_ref']);
        $this->addUnique('merchant_payouts', ['stripe_transfer_id']);
        $this->addUnique('merchant_payouts', ['idempotency_key']);
    }

    /** For tests only. Never on live. */
    public function down(): void
    {
        Schema::table('merchant_payouts', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
            $table->dropUnique(['stripe_transfer_id']);
        });
        Schema::table('credit_ledger_entries', fn (Blueprint $table) => $table->dropUnique(['type', 'once_ref']));
        Schema::table('credit_ledger_entries', fn (Blueprint $table) => $table->dropColumn('once_ref'));
    }

    private function addUnique(string $table, array $columns): void
    {
        if (! Schema::hasIndex($table, $columns, 'unique')) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique($columns));
        }
    }

    /** Counts only: no id, name or amount reaches the deploy log. */
    private function stopOnRepeats(): void
    {
        $lines = DB::table('credit_ledger_entries')->selectRaw('type, '.self::ONCE_REF.' as record')->whereRaw('('.self::ONCE_REF.') is not null');
        $found = DB::query()->fromSub($lines, 'line')->groupBy('type', 'record')->havingRaw('COUNT(*) > 1')->pluck('type')
            ->countBy()->map(fn (int $n, string $type) => "{$type}: {$n}")->values();

        foreach (['stripe_transfer_id', 'idempotency_key'] as $column) {
            $n = DB::table('merchant_payouts')->whereNotNull($column)->groupBy($column)->havingRaw('COUNT(*) > 1')->pluck($column)->count();
            if ($n > 0) {
                $found->push("payouts sharing one {$column}: {$n}");
            }
        }

        if ($found->isNotEmpty()) {
            throw new RuntimeException('Nothing was changed. Some one-time records are there more than once ('.$found->implode(', ').'). A person must look before this can be added.');
        }
    }
};
