<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A stricter merchant application (ADR 0058). Runs on the live RDS database,
 * so it only adds: no existing row, balance or ledger entry changes, every new
 * column on an old table may be empty, and older code never reads any of it
 * (MerchantChecksMigrationSafetyTest).
 *
 * MySQL keeps the steps done before one that failed, so each step is skipped
 * when it is already there: running it again finishes the rest.
 *
 * Holds what a shop tells us about itself. Never a Social Security number, tax
 * ID or bank detail, and never the name DC has for a licence: only whether it
 * matched. Never rolled back on live.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->addColumns('merchant_applications', [
            'legal_name' => fn (Blueprint $table) => $table->string('legal_name', 160),
            'licence_number' => fn (Blueprint $table) => $table->string('licence_number', 20),            // empty: "I don't have it with me"
            'applicant_name' => fn (Blueprint $table) => $table->string('applicant_name', 120),
            'applicant_role' => fn (Blueprint $table) => $table->string('applicant_role', 16),            // owner | manager
            'phone' => fn (Blueprint $table) => $table->string('phone', 20),
            'location_count' => fn (Blueprint $table) => $table->unsignedSmallInteger('location_count'),  // sister brands included
            'is_franchise' => fn (Blueprint $table) => $table->boolean('is_franchise'),
            'outside_control' => fn (Blueprint $table) => $table->boolean('outside_control'),
            'dc_area_based' => fn (Blueprint $table) => $table->boolean('dc_area_based'),
            'email_confirmed_at' => fn (Blueprint $table) => $table->timestamp('email_confirmed_at'),
            'previous_application_id' => fn (Blueprint $table) => $table->unsignedBigInteger('previous_application_id'),   // a declined one; may be deleted before this one
            'correction_requested_at' => fn (Blueprint $table) => $table->timestamp('correction_requested_at'),
            'correction_note' => fn (Blueprint $table) => $table->text('correction_note'),
        ]);

        $this->addColumns('merchant_application_events', [
            'checklist' => fn (Blueprint $table) => $table->json('checklist'),   // what the reviewer confirmed, and why each open line was accepted
        ]);

        $this->addColumns('merchants', [
            'legal_name' => fn (Blueprint $table) => $table->string('legal_name', 160),
            'licence_number' => fn (Blueprint $table) => $table->string('licence_number', 20),
            'confirmation_needed_at' => fn (Blueprint $table) => $table->timestamp('confirmation_needed_at'),   // set: waits for the platform admin, and no payout is sent
            'confirmed_at' => fn (Blueprint $table) => $table->timestamp('confirmed_at'),                       // empty on a shop from before these checks
            'suspended_at' => fn (Blueprint $table) => $table->timestamp('suspended_at'),
            'payouts_paused_at' => fn (Blueprint $table) => $table->timestamp('payouts_paused_at'),
            'left_at' => fn (Blueprint $table) => $table->timestamp('left_at'),
        ]);

        // What the applicant signed: append-only, a new one for each correction.
        $this->create('merchant_application_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_application_id')->constrained('merchant_applications')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('role', 16);
            $table->string('wording_version', 10);
            $table->json('answers');
            $table->timestamp('signed_at');
        });

        // Each automatic check, each time it ran: append-only, the newest counts.
        $this->create('merchant_application_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_application_id')->constrained('merchant_applications')->cascadeOnDelete();
            $table->string('name', 24);
            $table->string('result', 12);      // passed | failed | not_checked
            $table->string('reason', 40);      // a short code, never a name
            $table->timestamp('checked_at');
        });

        // Everything a person decides about a shop after its application: append-only.
        $this->create('merchant_status_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('action', 32);
            $table->text('reason');
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();   // empty: the app itself
            $table->timestamp('created_at')->useCurrent();
        });

        // A live shop asking for a new name or address. One open request per shop: open_merchant_id is
        // worked out by the database, never written, and empty values don't count.
        $this->create('merchant_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('kind', 16);        // name | address
            $table->json('old_details');
            $table->json('new_details');
            $table->string('status', 16)->default('requested');   // requested | approved | declined | withdrawn
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->unsignedBigInteger('open_merchant_id')
                ->virtualAs("case when status = 'requested' then merchant_id end")
                ->nullable()->unique();
            $table->timestamps();
        });
    }

    /** @param  array<string, Closure>  $columns */
    private function addColumns(string $table, array $columns): void
    {
        $missing = array_diff_key($columns, array_flip(Schema::getColumnListing($table)));
        if ($missing !== []) {
            Schema::table($table, function (Blueprint $blueprint) use ($missing) {
                foreach ($missing as $add) {
                    $add($blueprint)->nullable();
                }
            });
        }
    }

    private function create(string $table, Closure $columns): void
    {
        if (! Schema::hasTable($table)) {
            Schema::create($table, $columns);
        }
    }

    /** For tests only. Never on live. */
    public function down(): void
    {
        foreach (['merchant_change_requests', 'merchant_status_changes', 'merchant_application_checks', 'merchant_application_statements'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('merchants', fn (Blueprint $table) => $table->dropColumn(['legal_name', 'licence_number', 'confirmation_needed_at', 'confirmed_at', 'suspended_at', 'payouts_paused_at', 'left_at']));
        Schema::table('merchant_application_events', fn (Blueprint $table) => $table->dropColumn('checklist'));
        Schema::table('merchant_applications', fn (Blueprint $table) => $table->dropColumn(['legal_name', 'licence_number', 'applicant_name', 'applicant_role', 'phone', 'location_count', 'is_franchise',
            'outside_control', 'dc_area_based', 'email_confirmed_at', 'previous_application_id', 'correction_requested_at', 'correction_note']));
    }
};
