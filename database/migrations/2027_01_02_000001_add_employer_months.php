<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Easier months for employers (ADR 0061). Runs on the live RDS database, so it
 * only adds: empty columns and three empty tables. No existing row changes, and
 * older code never reads any of it. Each part is skipped if it is already
 * there, so a run that stopped halfway on MySQL can simply run again.
 *
 * Groups and leaving are never sent to either AI, and an employer never sees
 * anything in the users columns or in sign_in_email_changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Groups with their own monthly amount. Archived, never deleted.
        if (! Schema::hasTable('employee_groups')) {
            Schema::create('employee_groups', function (Blueprint $table) {
                $table->id();
                $table->foreignId('employer_id')->constrained();
                $table->string('name', 60);
                $table->unsignedInteger('monthly_cents');
                $table->timestamp('archived_at')->nullable();
                $table->timestamps();
                $table->unique(['employer_id', 'name']);
            });
        }

        $this->addColumn('employees', 'employee_group_id', fn (Blueprint $table) => $table->foreignId('employee_group_id')->nullable()->constrained());   // empty = the standard amount
        $this->addColumn('employees', 'left_at', fn (Blueprint $table) => $table->timestamp('left_at')->nullable());                                      // empty = works here; set = no new gifts
        $this->addColumn('employees', 'invite_email', fn (Blueprint $table) => $table->string('invite_email', 254)->nullable());                          // from an upload, cleared once the invite is made

        // The person's own address. Saved here only after they opened the link sent to it.
        $this->addColumn('users', 'personal_email', fn (Blueprint $table) => $table->string('personal_email', 254)->nullable()->unique());
        $this->addColumn('users', 'personal_email_confirmed_at', fn (Blueprint $table) => $table->timestamp('personal_email_confirmed_at')->nullable());
        $this->addColumn('users', 'personal_email_asked_at', fn (Blueprint $table) => $table->timestamp('personal_email_asked_at')->nullable());          // "Not now" on the first sign-in invitation
        // Set = no link that could open the account goes to its sign-in address. "They're back" never clears it: only the person does, signed in.
        $this->addColumn('users', 'sign_in_email_untrusted_at', fn (Blueprint $table) => $table->timestamp('sign_in_email_untrusted_at')->nullable());

        // Who marked someone as left or back, and when. Append-only.
        if (! Schema::hasTable('employee_leaving_changes')) {
            Schema::create('employee_leaving_changes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('employee_id')->constrained();
                $table->boolean('left');
                $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('created_at')->nullable();
                $table->index(['employee_id', 'id']);
            });
        }

        // Adding a personal email, or moving the sign-in. Deleted 30 days after it ends.
        if (! Schema::hasTable('sign_in_email_changes')) {
            Schema::create('sign_in_email_changes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('open_user_id')->nullable()->unique()->constrained('users')->cascadeOnDelete();   // the same login while open, then empty: one open change each
                $table->string('kind', 16);                         // personal | move | local_goods
                $table->string('new_email', 254);
                $table->char('token_hash', 64)->nullable()->unique();   // SHA-256 of the link's secret part, cleared once used
                $table->timestamp('expires_at')->nullable();

                // Moved by Local Goods only: all of these before anything moves.
                $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('hr_confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('hr_confirmed_at')->nullable();
                $table->string('proof', 32)->nullable();            // which kind of proof, never the answer
                $table->timestamp('proved_at')->nullable();
                $table->unsignedTinyInteger('failed_proofs')->default(0);
                $table->timestamp('notified_at')->nullable();       // when the notice to the old address was sent
                $table->timestamp('waits_until')->nullable();

                $table->timestamp('completed_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index('created_at');                        // for the daily purge
            });
        }
    }

    /** For tests only. Never on live. */
    public function down(): void
    {
        Schema::dropIfExists('sign_in_email_changes');
        Schema::dropIfExists('employee_leaving_changes');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['personal_email']);
            $table->dropColumn(['personal_email', 'personal_email_confirmed_at', 'personal_email_asked_at', 'sign_in_email_untrusted_at']);
        });
        Schema::table('employees', function (Blueprint $table) {
            $table->dropForeign(['employee_group_id']);
            $table->dropColumn(['employee_group_id', 'left_at', 'invite_email']);
        });
        Schema::dropIfExists('employee_groups');
    }

    private function addColumn(string $table, string $column, Closure $definition): void
    {
        if (! Schema::hasColumn($table, $column)) {
            Schema::table($table, $definition);
        }
    }
};
