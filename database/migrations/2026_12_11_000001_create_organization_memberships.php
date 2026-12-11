<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which organizations a login belongs to (ADR 0047, step 1). Additive only:
 * one new table, nothing else added, changed or dropped
 * (MembershipsMigrationSafetyTest).
 *
 * The backfill writes one row per existing login, from today's links:
 * - platform_admin: the platform (no organization id);
 * - bid_admin: the default district (config districts.default_slug);
 * - employer_admin: the one employer (there is exactly one; anything else
 *   stops the migration before it changes anything, rather than guess);
 * - employee: the employer of the employees row it is linked to;
 * - merchant: each merchant it is linked to.
 * Judges (reviewers) get none. It only inserts rows that aren't there yet,
 * so running it again changes nothing. Query builder only: the migration
 * must not change when the app's models do.
 *
 * users.role, employees.user_id and merchants.user_id stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Every check before the table is made: MySQL can't roll back DDL, and
        // a half-done migration would leave a table behind for the next deploy.
        $targets = $this->targets();

        if (! Schema::hasTable('organization_memberships')) {
            Schema::create('organization_memberships', function (Blueprint $table) {
                $table->id();
                // Kept while the account exists.
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('organization_type', 16);
                $table->unsignedBigInteger('organization_id')->nullable();
                $table->string('role', 32);
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                // invitations arrives in ADR 0047 step 6; no foreign key until then.
                $table->unsignedBigInteger('invitation_id')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['user_id', 'organization_type', 'organization_id', 'role'], 'org_memberships_unique');
                $table->index(['organization_type', 'organization_id'], 'org_memberships_organization');
                $table->index(['user_id', 'revoked_at'], 'org_memberships_user_active');
            });
        }

        $this->insertMissing($targets);
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_memberships');
    }

    /** Runs the backfill again (MembershipsMigrationSafetyTest): only missing rows are added. */
    public function backfill(): int
    {
        return $this->insertMissing($this->targets());
    }

    /**
     * The membership each existing login should have. Throws, changing
     * nothing, when an employer admin or BID admin can't be linked for sure.
     *
     * @return list<array{user_id: int, organization_type: string, organization_id: ?int, role: string}>
     */
    private function targets(): array
    {
        $usersWith = fn (string $role) => DB::table('users')->where('role', $role)->orderBy('id')->pluck('id')->all();
        $rows = [];

        foreach ($usersWith('platform_admin') as $id) {
            $rows[] = $this->row($id, 'platform', null, 'platform_admin');
        }

        $bidAdmins = $usersWith('bid_admin');
        if ($bidAdmins !== []) {
            $slug = (string) config('districts.default_slug');
            $district = DB::table('districts')->where('slug', $slug)->value('id');
            if ($district === null) {
                throw new RuntimeException("Can't link BID admins: the default district \"{$slug}\" doesn't exist. Nothing was changed.");
            }
            foreach ($bidAdmins as $id) {
                $rows[] = $this->row($id, 'district', (int) $district, 'bid_admin');
            }
        }

        $employerAdmins = $usersWith('employer_admin');
        if ($employerAdmins !== []) {
            $employers = DB::table('employers')->orderBy('id')->pluck('id')->all();
            if (count($employers) !== 1) {
                throw new RuntimeException("Can't link employer admins: found ".count($employers).' employers, expected exactly 1. Nothing was changed.');
            }
            foreach ($employerAdmins as $id) {
                $rows[] = $this->row($id, 'employer', (int) $employers[0], 'employer_admin');
            }
        }

        $employees = DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')
            ->where('users.role', 'employee')->orderBy('employees.id')->get(['employees.user_id', 'employees.employer_id']);
        foreach ($employees as $e) {
            $rows[] = $this->row((int) $e->user_id, 'employer', (int) $e->employer_id, 'employee');
        }

        $merchants = DB::table('merchants')->join('users', 'users.id', '=', 'merchants.user_id')
            ->where('users.role', 'merchant')->orderBy('merchants.id')->get(['merchants.user_id', 'merchants.id']);
        foreach ($merchants as $m) {
            $rows[] = $this->row((int) $m->user_id, 'merchant', (int) $m->id, 'merchant');
        }

        return $rows;
    }

    private function row(int $user, string $type, ?int $organization, string $role): array
    {
        return ['user_id' => $user, 'organization_type' => $type, 'organization_id' => $organization, 'role' => $role];
    }

    /** Inserts the rows that don't exist yet (checked one by one: the unique index can't see a null organization id). */
    private function insertMissing(array $targets): int
    {
        $now = now();
        $added = 0;

        foreach ($targets as $row) {
            $exists = DB::table('organization_memberships')
                ->where('user_id', $row['user_id'])
                ->where('organization_type', $row['organization_type'])
                ->where('role', $row['role'])
                ->where(fn ($q) => $row['organization_id'] === null ? $q->whereNull('organization_id') : $q->where('organization_id', $row['organization_id']))
                ->exists();

            if (! $exists) {
                DB::table('organization_memberships')->insert($row + ['created_at' => $now, 'updated_at' => $now]);
                $added++;
            }
        }

        return $added;
    }
};
