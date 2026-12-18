<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Employer self sign-up (ADR 0047 §3, step 8). Additive only: four new
 * tables, one nullable column on districts, and employers.bid_id made
 * nullable. No row changes (EmployerSignupMigrationSafetyTest).
 *
 * - employer_applications + employer_application_events: the same shape
 *   and guarantees as the merchant ones (status token hash only,
 *   append-only events).
 * - employer_terms_acceptances: append-only, one row per acceptance, so a
 *   new terms version never overwrites the earlier attestation.
 * - districts.employer_signup_opened_at + district_signup_changes: the
 *   platform admin's explicit switch that opens a real district to the
 *   sign-up form, with who, when and why.
 * - employers.bid_id nullable: an employer approved in a district with no
 *   BID row (decision 15) has no BID. Nothing in app/ reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employer_applications')) {
            return;
        }

        $this->bidIdNullable(true);

        Schema::table('districts', function (Blueprint $table) {
            $table->timestamp('employer_signup_opened_at')->nullable();
        });

        Schema::create('district_signup_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('district_id')->constrained('districts');
            $table->string('action', 8);
            $table->text('reason');
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('employer_applications', function (Blueprint $table) {
            $table->id();
            $table->string('organization_name', 120);
            $table->foreignId('district_id')->constrained('districts');
            $table->string('office_address', 200);
            $table->string('matched_address')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('contact_name', 120);
            $table->string('contact_title', 120);
            $table->string('contact_email', 254);
            $table->unsignedInteger('headcount');
            $table->string('status', 24)->default('applied');
            $table->char('status_token_hash', 64)->unique();
            $table->timestamp('prototype_acknowledged_at')->nullable();
            $table->timestamp('attested_at')->nullable();
            $table->string('terms_version', 32);
            $table->text('decline_reason')->nullable();
            $table->foreignId('employer_id')->nullable()->constrained('employers')->nullOnDelete();
            $table->foreignId('invitation_id')->nullable()->constrained('invitations')->nullOnDelete();
            $table->timestamps();
            $table->index('status');
        });

        Schema::create('employer_application_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employer_application_id')->constrained('employer_applications')->cascadeOnDelete();
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->string('actor', 16);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('employer_terms_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employer_id')->constrained('employers');
            $table->string('terms_version', 32);
            $table->foreignId('accepted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('accepted_by_name', 120);
            $table->string('accepted_by_title', 120);
            $table->timestamp('accepted_at');
            $table->index(['employer_id', 'id']);
        });
    }

    public function down(): void
    {
        // Refuse before any DDL: an employer with no BID can't go back to NOT NULL. Since ADR 0047
        // step 11 (part A) nothing writes bid_id, so a missing one is filled from the district's BID;
        // only an employer whose district has no BID row is refused.
        if (DB::table('employers')->whereNull('bid_id')->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('bids')
            ->whereColumn('bids.district_id', 'employers.district_id'))->exists()) {
            throw new RuntimeException('Some employers have no BID (employers.bid_id is null), so it can\'t be made required again. Nothing was changed.');
        }
        DB::table('employers')->whereNull('bid_id')
            ->update(['bid_id' => DB::raw('(select bids.id from bids where bids.district_id = employers.district_id)')]);

        Schema::dropIfExists('employer_terms_acceptances');
        Schema::dropIfExists('employer_application_events');
        Schema::dropIfExists('employer_applications');
        Schema::dropIfExists('district_signup_changes');
        if (Schema::hasColumn('districts', 'employer_signup_opened_at')) {
            Schema::table('districts', fn (Blueprint $table) => $table->dropColumn('employer_signup_opened_at'));
        }
        $this->bidIdNullable(false);
    }

    /** MySQL won't always change a column a foreign key points through: take the key off, change it, put it back. */
    private function bidIdNullable(bool $nullable): void
    {
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        if ($mysql) {
            Schema::table('employers', fn (Blueprint $table) => $table->dropForeign(['bid_id']));
        }
        Schema::table('employers', function (Blueprint $table) use ($nullable) {
            $table->unsignedBigInteger('bid_id')->nullable($nullable)->change();
        });
        if ($mysql) {
            Schema::table('employers', fn (Blueprint $table) => $table->foreign('bid_id')->references('id')->on('bids'));
        }
    }
};
