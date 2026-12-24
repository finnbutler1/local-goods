<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money changed in the Stripe Dashboard (ADR 0051). Runs on the live RDS
 * database, so it only adds: four empty tables and two empty (nullable)
 * ledger columns. No existing column, row, ledger line or balance changes.
 *
 * - stripe_changes: one row per refund, dispute or transfer reversal
 *   (stripe_id unique), and which of our records it affects.
 * - stripe_movements: append-only, one row each time Stripe moved money for
 *   one of them. balance_transaction_id is required and unique, so the same
 *   movement can never be saved twice.
 * - stripe_shortfall_settlements: append-only, a platform admin's decision to
 *   collect or cover a shortfall. request_key makes a double click settle once.
 * - money_checks: the daily check's result, one row per day in DC (ran_on).
 * - credit_ledger_entries.stripe_movement_id / .stripe_shortfall_settlement_id:
 *   what a line was written for, and at most one line of each type for each.
 *
 * Deletes: every link to a money record refuses the delete (no action), so
 * nothing here can lose its record and no history can go with one. The links
 * to a person become empty, and so does a daily check's link to its solvency
 * result, so removing those never fails or takes a row with it.
 *
 * Never rolled back on live: docs/runbooks/rollback-stripe-changes.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Stripe ids differ by capital letters; MySQL's default would treat two such ids as the same one.
        $exact = DB::getDriverName() === 'mysql' ? 'utf8mb4_bin' : null;

        Schema::create('stripe_changes', function (Blueprint $table) use ($exact) {
            $table->id();
            $table->string('kind', 24);
            $table->string('stripe_id', 64)->collation($exact)->unique();
            $table->string('stripe_parent_id', 64)->collation($exact)->nullable()->index();
            $table->foreignId('credit_purchase_id')->nullable()->constrained();
            $table->foreignId('bid_program_fee_payment_id')->nullable()->constrained();
            $table->foreignId('merchant_payout_id')->nullable()->constrained();
            $table->foreignId('operating_sweep_id')->nullable()->constrained();
            $table->unsignedBigInteger('amount_cents');
            $table->string('currency', 3);
            $table->string('status', 32);
            $table->string('reason', 64)->nullable();
            $table->string('state', 16)->index();
            $table->timestamp('stripe_created_at')->nullable();
            $table->unsignedBigInteger('read_at_ms');
            $table->timestamps();
        });

        Schema::create('stripe_movements', function (Blueprint $table) use ($exact) {
            $table->id();
            $table->foreignId('stripe_change_id')->constrained();
            $table->string('balance_transaction_id', 64)->collation($exact)->unique();
            $table->string('type', 24);
            $table->bigInteger('amount_cents'); // negative = left our Stripe balance, positive = came back
            $table->unsignedBigInteger('fee_cents')->default(0);
            $table->timestamp('occurred_at')->nullable();
            $table->string('recorded_via', 16);
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('stripe_shortfall_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stripe_change_id')->constrained();
            $table->string('method', 16);
            $table->unsignedBigInteger('amount_cents');
            $table->unsignedBigInteger('reviewed_against_cents');
            $table->text('reason');
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('request_key')->unique();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('money_checks', function (Blueprint $table) {
            $table->id();
            $table->date('ran_on')->unique();
            $table->string('status', 16);
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->boolean('fully_checked')->nullable();
            $table->foreignId('solvency_check_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('mismatch_count')->nullable();
            $table->json('mismatches')->nullable();
            $table->unsignedBigInteger('open_shortfall_cents')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::table('credit_ledger_entries', function (Blueprint $table) {
            $table->foreignId('stripe_movement_id')->nullable()->constrained();
            $table->foreignId('stripe_shortfall_settlement_id')->nullable()->constrained();
            $table->unique(['stripe_movement_id', 'type'], 'ledger_stripe_movement_type_unique');
            $table->unique(['stripe_shortfall_settlement_id', 'type'], 'ledger_shortfall_settlement_type_unique');
        });
    }

    /** For tests only. Never on live. */
    public function down(): void
    {
        Schema::table('credit_ledger_entries', function (Blueprint $table) {
            $table->dropForeign(['stripe_movement_id']);
            $table->dropForeign(['stripe_shortfall_settlement_id']);
            $table->dropUnique('ledger_stripe_movement_type_unique');
            $table->dropUnique('ledger_shortfall_settlement_type_unique');
            $table->dropColumn(['stripe_movement_id', 'stripe_shortfall_settlement_id']);
        });

        Schema::dropIfExists('money_checks');
        Schema::dropIfExists('stripe_shortfall_settlements');
        Schema::dropIfExists('stripe_movements');
        Schema::dropIfExists('stripe_changes');
    }
};
