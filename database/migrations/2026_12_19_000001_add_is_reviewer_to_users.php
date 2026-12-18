<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retiring users.role, part A (ADR 0047 step 11). Additive only.
 *
 * Reviewers (judges) have no membership, so until now they were known only
 * by users.role = 'judge'. users.is_reviewer (default false) is that marker
 * without the role column: backfilled true for every judge here, and set by
 * ReviewerLinks::invite and the public judge seed from now on. No other row
 * or column changes; users.role is still written for a rollback (part B
 * drops it).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'is_reviewer')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_reviewer')->default(false);
            });
        }

        if (Schema::hasColumn('users', 'role')) {
            DB::table('users')->where('role', 'judge')->update(['is_reviewer' => true]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'is_reviewer')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('is_reviewer');
            });
        }
    }
};
