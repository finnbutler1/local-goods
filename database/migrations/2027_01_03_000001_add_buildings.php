<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Residential buildings (ADR 0062). Runs on the live RDS database, so it only
 * adds: every organization there reads "employer", and nothing else about it
 * changes. Older code never reads any of it. Each column is skipped if it is
 * already there, so a run that stopped halfway on MySQL can simply run again.
 *
 * The kind and the occasion amounts are never sent to either AI.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->addColumn('kind', fn (Blueprint $t) => $t->string('kind', 16)->default('employer'));
        // Empty = that occasion is off.
        foreach (['move_in_cents', 'renewal_cents', 'referral_cents'] as $column) {
            $this->addColumn($column, fn (Blueprint $t) => $t->unsignedInteger($column)->nullable());
        }
    }

    /** For tests only. Never on live. */
    public function down(): void
    {
        Schema::table('employers', fn (Blueprint $t) => $t->dropColumn(['kind', 'move_in_cents', 'renewal_cents', 'referral_cents']));
    }

    private function addColumn(string $column, Closure $definition): void
    {
        if (! Schema::hasColumn('employers', $column)) {
            Schema::table('employers', $definition);
        }
    }
};
