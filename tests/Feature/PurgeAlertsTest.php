<?php

namespace Tests\Feature;

use App\Enums\AlertKind;
use App\Models\AlertProblem;
use App\Models\AlertSend;
use App\Models\AppError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** alerts:purge (ADR 0055): a year, 90 days for error counts, and never an open problem or its email's record. */
class PurgeAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_deletes_only_what_is_old_and_finished(): void
    {
        $this->travelTo('2026-12-28 12:00');
        $old = now()->subMonths(13);
        $recent = now()->subMonths(11);
        $email = fn ($at) => AlertSend::forceCreate(['key' => 'k'.uniqid(), 'kind' => 'urgent', 'status' => 'sent', 'attempted_at' => $at, 'created_at' => $at, 'updated_at' => $at])->id;
        $problem = fn (?string $key, $at, $fixed, $mail) => AlertProblem::create(['kind' => AlertKind::PaymentsBlocked, 'level' => 'urgent', 'open_key' => $key,
            'first_seen_at' => $at, 'last_seen_at' => $at, 'fixed_at' => $fixed, 'start_email_id' => $mail])->id;

        $open = $problem('still-open', $old, null, $openMail = $email($old));
        $problem(null, $old, $old, $email($old));
        $kept = $problem(null, $recent, $recent, $keptMail = $email($recent));
        foreach ([91, 89] as $days) {
            AppError::create(['fingerprint' => str_repeat('a', 64), 'period_start' => now()->subDays($days), 'kind' => 'app_error', 'place' => 'Example at app/Example.php:'.$days, 'count' => 1]);
        }

        $this->artisan('alerts:purge', ['--dry-run' => true])->expectsOutputToContain('Would delete 1 fixed problem(s) and 1 alert email record(s) older than 12 months, and 1 error count(s) older than 90 days.')->assertSuccessful();
        $this->assertSame(3, AlertProblem::count());
        $this->artisan('alerts:purge')->expectsOutputToContain('Deleted 1 fixed problem(s)')->assertSuccessful();

        $this->assertSame([$open, $kept], AlertProblem::orderBy('id')->pluck('id')->all());
        $this->assertSame([$openMail, $keptMail], AlertSend::orderBy('id')->pluck('id')->all());
        $this->assertSame($openMail, AlertProblem::find($open)->start_email_id, 'Still marked as emailed, so it is not emailed again');
        $this->assertSame(1, AppError::count());
    }
}
