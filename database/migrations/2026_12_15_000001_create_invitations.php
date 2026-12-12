<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invite links (ADR 0047 §4, step 6). Additive only: one new table, no
 * other table, column or row changes (InvitationsMigrationSafetyTest).
 *
 * The token itself is never stored: only its SHA-256 (token_hash), cleared
 * once the invite is used or revoked. An invite is for one email, one role
 * and one organization, and for an employee invite one roster row.
 *
 * previous_*: when accepting an invite revives a membership that had been
 * removed, the removal (when, by whom, why) is copied here first, so every
 * removal survives every revive.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invitations')) {
            return;
        }

        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64)->nullable()->unique();
            $table->string('organization_type', 16);
            $table->unsignedBigInteger('organization_id');
            $table->string('role', 32);
            $table->string('email');
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('invited_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('restored_membership_id')->nullable();
            $table->timestamp('previous_revoked_at')->nullable();
            $table->foreignId('previous_revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('previous_revoke_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['organization_type', 'organization_id']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitations');
    }
};
