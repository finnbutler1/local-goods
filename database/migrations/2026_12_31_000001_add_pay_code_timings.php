<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How long paying at a counter takes (ADR 0059). Only adds empty columns:
 * codes from before stay empty. Never sent to the fraud AI.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pay_codes', function (Blueprint $table) {
            $table->timestamp('looked_up_at')->nullable();       // when the shop first opened the code
            $table->string('looked_up_by', 8)->nullable();       // "scan" or "typed"
            $table->unsignedInteger('check_ms')->nullable();     // how long Confirm took, in milliseconds
        });
    }

    public function down(): void
    {
        Schema::table('pay_codes', function (Blueprint $table) {
            $table->dropColumn(['looked_up_at', 'looked_up_by', 'check_ms']);
        });
    }
};
