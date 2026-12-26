<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The automatic payment limit (ADR 0053). Runs on the live RDS database, so
 * it only adds: no existing payment, balance or ledger entry changes, and
 * older code never reads any of it (PaymentLimitsMigrationSafetyTest).
 *
 * - payment_limit_changes: every change to the limits (append-only). The
 *   newest row is the current one, and the table is the audit log. The first
 *   row, $50 and $75, is written here: with no row every payment waits.
 * - redemptions.limit_*: the limits a payment was checked against, the
 *   24-hour total it made, and why it had to wait, if it did. All empty on
 *   payments made before this.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_limit_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('payment_cents');                  // over this, one payment waits
            $table->unsignedInteger('daily_cents');                    // over this in 24 hours, per employee
            $table->unsignedInteger('previous_payment_cents')->nullable();
            $table->unsignedInteger('previous_daily_cents')->nullable();
            $table->text('reason');
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        DB::table('payment_limit_changes')->insert([
            'payment_cents' => 5000,
            'daily_cents' => 7500,
            'reason' => 'Set when the limit was introduced.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::table('redemptions', function (Blueprint $table) {
            $table->string('limit_reason', 32)->nullable();            // over_payment | over_daily | not_set
            $table->unsignedInteger('limit_payment_cents')->nullable();
            $table->unsignedInteger('limit_daily_cents')->nullable();
            $table->unsignedInteger('limit_daily_total_cents')->nullable();
        });
    }

    /** For tests only. Never on live. */
    public function down(): void
    {
        Schema::table('redemptions', fn (Blueprint $table) => $table->dropColumn(['limit_reason', 'limit_payment_cents', 'limit_daily_cents', 'limit_daily_total_cents']));
        Schema::dropIfExists('payment_limit_changes');
    }
};
