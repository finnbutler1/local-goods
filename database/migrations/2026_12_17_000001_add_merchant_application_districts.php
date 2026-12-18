<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Merchant applications choose their district (ADR 0047 step 9). Additive:
 *
 * - districts.merchant_applications_opened_at: the platform admin's switch
 *   that opens a district to the Apply to join form.
 * - district_signup_changes.kind ("employer" or "merchant", default
 *   "employer", so every step-8 row stays an employer change): one
 *   append-only log for both switches.
 * - merchants.bid_id nullable: a shop approved in a district with no BID
 *   row (decision 15) has no BID. Nothing in app/ reads it.
 *
 * The one row change: every demo district that exists now (on live, the
 * Golden Triangle) is opened to merchant applications, with one log row
 * each and no person as actor, so /apply keeps working exactly as before.
 */
return new class extends Migration
{
    public const BACKFILL_REASON = 'Open to merchant applications since Apply to join began (ADR 0031); set by the step-9 migration.';

    public function up(): void
    {
        if (Schema::hasColumn('districts', 'merchant_applications_opened_at')) {
            return;
        }

        $this->bidIdNullable(true);

        Schema::table('districts', function (Blueprint $table) {
            $table->timestamp('merchant_applications_opened_at')->nullable();
        });
        Schema::table('district_signup_changes', function (Blueprint $table) {
            $table->string('kind', 16)->default('employer');
        });

        $now = now();
        foreach (DB::table('districts')->where('is_demo', true)->orderBy('id')->pluck('id') as $id) {
            DB::table('districts')->where('id', $id)->update(['merchant_applications_opened_at' => $now]);
            DB::table('district_signup_changes')->insert([
                'district_id' => $id, 'kind' => 'merchant', 'action' => 'opened', 'reason' => self::BACKFILL_REASON,
                'changed_by_user_id' => null, 'created_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Refuse before any DDL or write. Since ADR 0047 step 11 (part A) nothing writes bid_id, so a
        // missing one is filled from the district's BID below; only a merchant whose district has no
        // BID row can't go back to NOT NULL.
        if (DB::table('merchants')->whereNull('bid_id')->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('bids')
            ->whereColumn('bids.district_id', 'merchants.district_id'))->exists()) {
            throw new RuntimeException('Some merchants have no BID (merchants.bid_id is null), so it can\'t be made required again. Nothing was changed.');
        }
        if (DB::table('district_signup_changes')->where('kind', 'merchant')->where('reason', '!=', self::BACKFILL_REASON)->exists()) {
            throw new RuntimeException('A person has opened or closed a district to merchant applications; that log can\'t be dropped. Nothing was changed.');
        }
        DB::table('merchants')->whereNull('bid_id')
            ->update(['bid_id' => DB::raw('(select bids.id from bids where bids.district_id = merchants.district_id)')]);

        DB::table('district_signup_changes')->where('kind', 'merchant')->delete();   // only the backfill's own rows are left
        Schema::table('district_signup_changes', fn (Blueprint $table) => $table->dropColumn('kind'));
        Schema::table('districts', fn (Blueprint $table) => $table->dropColumn('merchant_applications_opened_at'));
        $this->bidIdNullable(false);
    }

    /** MySQL won't always change a column a foreign key points through: take the key off, change it, put it back. */
    private function bidIdNullable(bool $nullable): void
    {
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        if ($mysql) {
            Schema::table('merchants', fn (Blueprint $table) => $table->dropForeign(['bid_id']));
        }
        Schema::table('merchants', function (Blueprint $table) use ($nullable) {
            $table->unsignedBigInteger('bid_id')->nullable($nullable)->change();
        });
        if ($mysql) {
            Schema::table('merchants', fn (Blueprint $table) => $table->foreign('bid_id')->references('id')->on('bids'));
        }
    }
};
