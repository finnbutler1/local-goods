<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alerts (ADR 0055). Runs on the live RDS database, so it only adds four
 * empty tables; nothing existing changes, and older code never reads them.
 *
 * None of them holds a name, address, amount, Stripe id, key, card detail or
 * an error's own message.
 *
 * Never rolled back on live.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Every alert email. "key" is unique, so two runs at once can't both send
        // one: the daily summary's is "summary:" and its date in DC.
        Schema::create('alert_emails', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->string('kind', 16);                       // urgent | app_errors | fixed | summary | sample
            $table->string('status', 16);                     // sending | sent | failed
            $table->unsignedInteger('attempts')->default(1);
            $table->timestamp('attempted_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['kind', 'created_at']);            // the daily limit counts app_errors only
        });

        // One row per problem, from when it starts until it is fixed. If it comes
        // back later, that is a new row.
        Schema::create('alert_problems', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 40);                       // payments_blocked, open_shortfall, app_error…
            $table->string('open_key', 100)->nullable()->unique();   // which problem; emptied when fixed, so only one can be open
            $table->string('level', 16);                      // urgent | summary
            $table->string('place', 191)->nullable();         // app errors only: type, file and line
            $table->unsignedInteger('count')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('clear_since')->nullable();     // fixed once this is 30 minutes old
            $table->timestamp('fixed_at')->nullable();
            $table->foreignId('start_email_id')->nullable()->constrained('alert_emails')->nullOnDelete();
            $table->foreignId('fixed_email_id')->nullable()->constrained('alert_emails')->nullOnDelete();
            $table->timestamps();
            $table->index('fixed_at');
        });

        // What requests wrote to the local file, counted per five minutes.
        Schema::create('app_errors', function (Blueprint $table) {
            $table->id();
            $table->char('fingerprint', 64);                  // SHA-256 of the kind, place and route
            $table->timestamp('period_start');
            $table->string('kind', 40);                       // app_error, webhook_refused, scheduled_command…
            $table->string('place', 191);                     // type, file and line; never the message
            $table->string('route', 100)->nullable();         // the route's name; never the address
            $table->unsignedInteger('count')->default(0);
            $table->timestamps();
            $table->unique(['fingerprint', 'period_start']);
            $table->index('period_start');                    // for the daily purge
        });

        // A few times to remember: the last scheduler run, and since when it has
        // run without a gap (no "missing" alert just after a deploy or restart).
        Schema::create('alert_state', function (Blueprint $table) {
            $table->string('name', 40)->primary();
            $table->timestamp('at')->nullable();
            $table->timestamps();
        });
    }

    /** For tests only. Never on live. */
    public function down(): void
    {
        Schema::dropIfExists('alert_state');
        Schema::dropIfExists('app_errors');
        Schema::dropIfExists('alert_problems');
        Schema::dropIfExists('alert_emails');
    }
};
