<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Email through Amazon SES (ADR 0047 step 10). Additive only; no existing
 * row changes:
 *
 * - users.email_verification_required (default false): set only on accounts
 *   made by an invite or a merchant application from now on. Every existing
 *   login (demo logins, the platform admin, judges) stays false, and nobody's
 *   email_verified_at is touched: we never claim an address was checked.
 * - invitations.email_proof_hash: SHA-256 of a second secret that only the
 *   emailed link carries, so accepting it proves the address.
 * - email_sends: a minimal send log (type, user id or a keyed hash of the
 *   address, status, time; never the address or the body), 90 days.
 * - email_opt_outs: optional email categories turned off, by a keyed hash of
 *   the address (applicants have no account).
 * - contact_replies: replies from the contact inbox, deleted with their
 *   message.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'email_verification_required')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('email_verification_required')->default(false);
            });
        }
        if (! Schema::hasColumn('invitations', 'email_proof_hash')) {
            Schema::table('invitations', function (Blueprint $table) {
                $table->string('email_proof_hash', 64)->nullable();
            });
        }

        if (! Schema::hasTable('email_sends')) {
            Schema::create('email_sends', function (Blueprint $table) {
                $table->id();
                $table->string('type', 40);
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->string('recipient_hash', 64)->index();
                $table->string('reference', 64)->nullable();
                $table->string('status', 16);
                $table->timestamp('created_at')->index();
            });
        }

        if (! Schema::hasTable('email_opt_outs')) {
            Schema::create('email_opt_outs', function (Blueprint $table) {
                $table->id();
                $table->string('email_hash', 64);
                $table->string('category', 32);
                $table->timestamp('created_at');
                $table->unique(['email_hash', 'category']);
            });
        }

        if (! Schema::hasTable('contact_replies')) {
            Schema::create('contact_replies', function (Blueprint $table) {
                $table->id();
                $table->foreignId('contact_message_id')->constrained()->cascadeOnDelete();
                $table->foreignId('replied_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('body');
                $table->string('status', 16);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_replies');
        Schema::dropIfExists('email_opt_outs');
        Schema::dropIfExists('email_sends');
        if (Schema::hasColumn('invitations', 'email_proof_hash')) {
            Schema::table('invitations', function (Blueprint $table) {
                $table->dropColumn('email_proof_hash');
            });
        }
        if (Schema::hasColumn('users', 'email_verification_required')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('email_verification_required');
            });
        }
    }
};
