<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The admin audit log (ADR 0056). Runs on the live RDS database, so it only
 * adds one empty table; nothing existing changes, and older code never reads it.
 *
 * No foreign keys on purpose: deleting an account or a record must never
 * change or remove what the log says about it. It holds account numbers, never
 * a name, email, password, code, key, card detail, IP address or typed text.
 *
 * Never rolled back on live.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_audit_events', function (Blueprint $table) {
            $table->id();
            $table->timestamp('occurred_at')->index();
            $table->string('action', 48);                            // App\Enums\AuditAction
            $table->string('actor_kind', 16);                        // person | command | deploy
            $table->unsignedBigInteger('actor_user_id')->nullable(); // account number
            $table->string('actor_role', 32)->nullable();            // the role they acted as
            $table->string('subject_type', 32)->nullable();          // redemption, invitation, user…
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->unsignedBigInteger('district_id')->nullable();
            $table->json('details')->nullable();                     // only the fields the action allows
            $table->index(['action', 'id']);
            $table->index(['actor_user_id', 'id']);
            $table->index(['district_id', 'id']);
        });
    }

    /** For tests only. Never on live. */
    public function down(): void
    {
        Schema::dropIfExists('admin_audit_events');
    }
};
