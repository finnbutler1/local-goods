<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll tax records for employers (ADR 0065). Runs on the live RDS database,
 * so it only adds: empty columns and one empty table. No existing row changes,
 * and older code never reads any of it. Each part is skipped if it is already
 * there, so a run that stopped halfway on MySQL can simply run again.
 *
 * Nothing here moves money, touches the ledger or is sent to either AI. No
 * Social Security number, salary, tax form, bank detail or typed note.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Who covers the employee's tax: employee | employer. Empty = not recorded (older gifts, and buildings always).
        $this->addColumn('credit_allocations', 'tax_cover', fn (Blueprint $t) => $t->string('tax_cover', 16)->nullable());

        // The person's number in the employer's own payroll system. Text, so leading zeros stay. Not unique here:
        // someone who left may hold the same one. PayrollNumbers keeps it unique among current people, under a lock.
        $this->addColumn('employees', 'payroll_number', fn (Blueprint $t) => $t->string('payroll_number', 20)->nullable());

        // HR's own rates for the estimate, in hundredths of a percent. Empty = none.
        $this->addColumn('employers', 'other_employer_tax_bps', fn (Blueprint $t) => $t->unsignedSmallInteger('other_employer_tax_bps')->nullable());
        $this->addColumn('employers', 'other_employee_tax_bps', fn (Blueprint $t) => $t->unsignedSmallInteger('other_employee_tax_bps')->nullable());

        // What payroll needs to know after a gift. Append-only: neither the gift nor a correction is ever edited.
        if (! Schema::hasTable('payroll_corrections')) {
            Schema::create('payroll_corrections', function (Blueprint $t) {
                $t->id();
                $t->foreignId('employer_id')->constrained();
                $t->foreignId('credit_allocation_id')->constrained();
                $t->string('kind', 24);                                 // cover_changed | given_by_mistake | repaid | cancelled
                $t->string('old_cover', 16)->nullable();                // cover_changed only; empty = was not recorded
                $t->string('new_cover', 16)->nullable();                // cover_changed only
                $t->unsignedInteger('amount_cents')->nullable();        // repaid only
                $t->date('repaid_on')->nullable();                      // repaid only: its year decides what payroll may correct
                $t->foreignId('cancels_id')->nullable()->unique()->constrained('payroll_corrections');   // cancelled only: which one. Unique, so once
                $t->string('once_ref', 40)->nullable()->unique();       // "mistake:123:1", and ":2" after that one was cancelled
                $t->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('created_at')->nullable();
                $t->index(['employer_id', 'created_at']);               // the payroll file, by period
            });
        }
    }

    /** For tests only. Never on live. */
    public function down(): void
    {
        Schema::dropIfExists('payroll_corrections');
        Schema::table('employers', fn (Blueprint $t) => $t->dropColumn(['other_employer_tax_bps', 'other_employee_tax_bps']));
        Schema::table('employees', fn (Blueprint $t) => $t->dropColumn('payroll_number'));
        Schema::table('credit_allocations', fn (Blueprint $t) => $t->dropColumn('tax_cover'));
    }

    private function addColumn(string $table, string $column, Closure $definition): void
    {
        if (! Schema::hasColumn($table, $column)) {
            Schema::table($table, $definition);
        }
    }
};
