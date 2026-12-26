<?php

use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

/*
 * The outside uptime check's page (ADR 0055), loaded outside the "web" group
 * on purpose (bootstrap/app.php): no session or cookie, so it can answer while
 * the database, which holds the sessions, is down.
 */
Route::get('/health', HealthController::class)->middleware('throttle:60,1,health')->name('health');
