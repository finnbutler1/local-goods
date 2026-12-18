<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retiring users.role, employers.bid_id and merchants.bid_id, part B
 * (ADR 0047 step 11). Since part A nothing reads them; this drops them.
 *
 * Refuses before any change ("Nothing was changed.") while:
 * - App\Support\LegacyColumns exists (part A's rollback writes are still in
 *   the code: deploy part B's code, not part A's, with this migration), or
 * - any login that isn't a reviewer has no membership row at all (the same
 *   check as memberships:audit). Logins whose memberships were all removed
 *   are fine (Finn).
 *
 * down() puts the three columns back (nullable) and fills them from the
 * current model, so a rollback plus an earlier release can work:
 * - users.role: 'judge' for reviewers; else the lowest-id active
 *   membership's role; else the most recently removed membership's role;
 *   else 'employee' (the column's old default).
 * - bid_id: the BID row of the employer's or merchant's district, else null.
 */
return new class extends Migration
{
    public const STILL_IN_CODE = 'App\\Support\\LegacyColumns still exists, so the release still writes users.role. Deploy step 11 part B\'s code with this migration. Nothing was changed.';

    /** Part A's class; a test points this at a class that exists to check the refusal. */
    public string $legacyClass = 'App\\Support\\LegacyColumns';

    public function up(): void
    {
        if (class_exists($this->legacyClass)) {
            throw new RuntimeException(self::STILL_IN_CODE);
        }
        $never = DB::table('users')->where('is_reviewer', false)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('organization_memberships')->whereColumn('organization_memberships.user_id', 'users.id'))
            ->count();
        if ($never > 0) {
            throw new RuntimeException(($never === 1 ? '1 login has' : "{$never} logins have").' no membership at all (run memberships:audit). Nothing was changed.');
        }

        $this->withoutForeignKeyChecks(function () {
            if (Schema::hasColumn('users', 'role')) {
                Schema::table('users', fn (Blueprint $table) => $table->dropIndex(['role']));
                Schema::table('users', fn (Blueprint $table) => $table->dropColumn('role'));
            }
            foreach (['employers', 'merchants'] as $name) {
                if (Schema::hasColumn($name, 'bid_id')) {
                    Schema::table($name, fn (Blueprint $table) => $table->dropForeign(['bid_id']));
                    Schema::table($name, fn (Blueprint $table) => $table->dropColumn('bid_id'));
                }
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'role')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('role')->nullable()->default('employee')->index();
            });
        }
        foreach (['employers', 'merchants'] as $name) {
            if (! Schema::hasColumn($name, 'bid_id')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->unsignedBigInteger('bid_id')->nullable();
                    $table->foreign('bid_id')->references('id')->on('bids');
                });
            }
        }

        DB::table('users')->where('is_reviewer', true)->update(['role' => 'judge']);
        DB::table('users')->where('is_reviewer', false)->update(['role' => DB::raw(
            '(select m.role from organization_memberships m where m.user_id = users.id and m.revoked_at is null order by m.id limit 1)'
        )]);
        DB::table('users')->where('is_reviewer', false)->whereNull('role')->update(['role' => DB::raw(
            '(select m.role from organization_memberships m where m.user_id = users.id order by m.revoked_at desc, m.id desc limit 1)'
        )]);
        DB::table('users')->whereNull('role')->update(['role' => 'employee']);

        foreach (['employers', 'merchants'] as $name) {
            DB::table($name)->whereNull('bid_id')->update(['bid_id' => DB::raw(
                "(select bids.id from bids where bids.district_id = {$name}.district_id)"
            )]);
        }
    }

    /** SQLite drops a column by rebuilding its table, which other tables point at: check those keys at commit. */
    private function withoutForeignKeyChecks(callable $change): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA defer_foreign_keys = ON');
        }
        $change();
    }
};
