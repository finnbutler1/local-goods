<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The demo world vs real organizations (ADR 0047 step 3, §7). Additive only:
 * one not-null boolean is_demo (default false) on districts, bids, employers
 * and merchants; nothing else is added, changed or dropped
 * (IsDemoMigrationSafetyTest).
 *
 * Everything that exists when the column arrives is fictional (the live site
 * holds only the demo world), so those rows are marked true. A table whose
 * column is already there is left alone, so running it again changes
 * nothing, and a row added later starts as real (false) unless the district
 * it belongs to says otherwise (App\Services\Districts\DemoWorld). On an
 * empty database there is nothing to mark. Query builder only: the
 * migration must not change when the app's models do.
 */
return new class extends Migration
{
    public const TABLES = ['districts', 'bids', 'employers', 'merchants'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasColumn($table, 'is_demo')) {
                continue;
            }

            Schema::table($table, function (Blueprint $t) {
                $t->boolean('is_demo')->default(false);
            });

            DB::table($table)->update(['is_demo' => true]);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasColumn($table, 'is_demo')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('is_demo');
                });
            }
        }
    }
};
