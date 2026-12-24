<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Pay again" (ADR 0051): a platform admin's decision to pay a merchant again
 * what was reversed in the Stripe Dashboard. Runs on the live RDS database, so
 * it only adds one empty table; nothing existing changes, and older code never
 * reads it.
 *
 * - reversed_payout_id: the payout that was reversed. Not unique: it can be
 *   reversed in parts, each paid again.
 * - payout_id: the new payout that pays it. Unique: one decision each.
 * - request_key: one per form shown, so a double click decides once.
 * - sent_at: when Stripe confirmed the new transfer; empty until then.
 * - open_payout_id: worked out by the database, never written: the reversed
 *   payout while unsent, otherwise empty. Unique, and empty values don't
 *   count, so one payout can have only one open "pay again" at a time.
 *
 * Deletes: neither payout can be deleted while this points at it. Removing the
 * person leaves the record, without who.
 *
 * Never rolled back on live: docs/runbooks/rollback-stripe-changes.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payout_repayments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reversed_payout_id')->constrained('merchant_payouts');
            $table->foreignId('payout_id')->unique()->constrained('merchant_payouts');
            $table->text('reason');
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('request_key')->unique();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedBigInteger('open_payout_id')
                ->virtualAs('case when sent_at is null then reversed_payout_id end')
                ->nullable()->unique();
            $table->timestamps();
        });
    }

    /** For tests only. Never on live. */
    public function down(): void
    {
        Schema::dropIfExists('payout_repayments');
    }
};
