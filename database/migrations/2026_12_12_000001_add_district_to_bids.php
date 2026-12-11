<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which district each BID runs (ADR 0047 step 2, decision 1: one BID per
 * district). Additive only: one nullable, unique column on bids, nothing
 * else added, changed or dropped (BidDistrictMigrationSafetyTest).
 *
 * The backfill links the one existing BID to the default district
 * (config districts.default_slug). On a new, empty database (tests, the
 * sandbox template, a fresh install) there is no BID yet and the seed links
 * it. With more than one BID, or no default district, it stops before
 * changing anything, rather than guess. It only fills an empty district_id,
 * so running it again changes nothing. Query builder only: the migration
 * must not change when the app's models do.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Every check before the column is added: MySQL can't roll back DDL.
        $target = $this->target();

        if (! Schema::hasColumn('bids', 'district_id')) {
            Schema::table('bids', function (Blueprint $table) {
                $table->foreignId('district_id')->nullable()->after('city')->unique()->constrained('districts');
            });
        }

        $this->link($target);
    }

    public function down(): void
    {
        Schema::table('bids', function (Blueprint $table) {
            $table->dropForeign(['district_id']);
            $table->dropUnique(['district_id']);
            $table->dropColumn('district_id');
        });
    }

    /** Runs the backfill again (BidDistrictMigrationSafetyTest): only an empty district_id is filled. */
    public function backfill(): int
    {
        return $this->link($this->target());
    }

    /**
     * [bid id, district id] to link, or null when there is no BID yet.
     * Throws, changing nothing, when the BID can't be linked for sure.
     *
     * @return array{0: int, 1: int}|null
     */
    private function target(): ?array
    {
        $bids = DB::table('bids')->orderBy('id')->pluck('id')->all();
        if ($bids === []) {
            return null;
        }
        if (count($bids) !== 1) {
            throw new RuntimeException("Can't link the BID to its district: found ".count($bids).' BIDs, expected at most 1. Nothing was changed.');
        }

        $slug = (string) config('districts.default_slug');
        $district = DB::table('districts')->where('slug', $slug)->value('id');
        if ($district === null) {
            throw new RuntimeException("Can't link the BID to its district: the default district \"{$slug}\" doesn't exist. Nothing was changed.");
        }

        return [(int) $bids[0], (int) $district];
    }

    /** @param  array{0: int, 1: int}|null  $target */
    private function link(?array $target): int
    {
        if ($target === null) {
            return 0;
        }

        return DB::table('bids')->where('id', $target[0])->whereNull('district_id')->update(['district_id' => $target[1]]);
    }
};
