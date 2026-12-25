<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Forms sent twice do their work once (ADR 0052). One row per form sent, found
 * by its one-time key. Runs on the live RDS database, so it only adds one
 * empty table; nothing existing changes, and older code never reads it.
 *
 * Holds no names, codes or links. Deleted after retention.form_submission_days.
 * Never rolled back on live.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('form_submissions', function (Blueprint $table) {
            $table->id();
            $table->char('key_hash', 64)->unique();   // SHA-256 of the form's one-time key
            $table->string('owner', 80);              // user:<id>, or guest:<scrambled session>
            $table->string('action', 40);             // order, give-credits, buy-credits…
            $table->char('fingerprint', 64);          // what was asked for, scrambled with APP_KEY
            $table->string('status', 16);             // working | done
            $table->unsignedInteger('attempt')->default(1);
            $table->json('result')->nullable();       // record ids only: no names, codes or links
            $table->timestamp('claimed_at');
            $table->timestamps();
            $table->index('created_at');              // for the daily purge
        });
    }

    /** For tests only. Never on live. */
    public function down(): void
    {
        Schema::dropIfExists('form_submissions');
    }
};
