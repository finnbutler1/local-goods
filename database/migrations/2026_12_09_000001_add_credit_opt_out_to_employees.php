<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employees can choose to stop receiving credits (ADR 0046). Additive only:
 *
 * - employees.credits_opted_out_at: when the employee chose to stop
 *   receiving credits; empty (the default for every existing row) means
 *   they receive them as before.
 * - credit_opt_out_changes: append-only log of every opt-out and opt-in
 *   (who, when, which way). No reason is asked for or stored.
 *
 * Nothing else is added, changed or dropped (CreditOptOutMigrationSafetyTest).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->timestamp('credits_opted_out_at')->nullable();
        });

        Schema::create('credit_opt_out_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained();
            $table->boolean('opted_out');
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['employee_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_opt_out_changes');

        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn('credits_opted_out_at');
        });
    }
};
