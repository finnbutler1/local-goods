<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why a membership was removed (ADR 0047 step 5). Additive only: one
 * nullable string on organization_memberships, empty on every existing row
 * (none has been removed yet); nothing else is added, changed or dropped
 * (MembershipRevokeReasonMigrationSafetyTest). The platform admin writes it
 * when removing a membership; the person it belonged to sees it on
 * /account/data, and memberships:purge deletes it with the row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('organization_memberships', 'revoke_reason')) {
            return;
        }

        Schema::table('organization_memberships', function (Blueprint $table) {
            $table->string('revoke_reason', 500)->nullable()->after('revoked_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('organization_memberships', function (Blueprint $table) {
            $table->dropColumn('revoke_reason');
        });
    }
};
