<?php

namespace Tests\Feature;

use App\Console\Commands\RetentionPreview;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Each retention purge runs once a day from the scheduler (in DC time, its
 * output appended to retention.log), reviewers:retire is never scheduled, and
 * retention:preview, the command Finn runs on the server before a deploy,
 * changes nothing.
 */
class RetentionScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_purge_is_scheduled_daily_and_reviewers_are_not(): void
    {
        $events = collect(app(Schedule::class)->events());

        foreach (RetentionPreview::DAILY_PURGES as $purge) {
            $matching = $events->filter(fn ($e) => str_ends_with((string) $e->command, ' '.$purge) || str_contains((string) $e->command, "'{$purge}'"));
            $this->assertCount(1, $matching, "{$purge} is scheduled once");
            $event = $matching->first();
            $this->assertMatchesRegularExpression('/^\d+ 3 \* \* \*$/', $event->expression, "{$purge} runs daily at 03:xx");
            $this->assertSame('America/New_York', $event->timezone);
            $this->assertTrue($event->withoutOverlapping);
            $this->assertSame(storage_path('logs/retention.log'), $event->output);
        }

        $this->assertFalse($events->contains(fn ($e) => str_contains((string) $e->command, 'reviewers:retire')));
        $purges = RetentionPreview::DAILY_PURGES;
        sort($purges);
        $this->assertSame(['address-lookups:purge', 'alerts:purge', 'applications:purge', 'audit-log:purge', 'cache:purge-expired', 'contact:purge', 'email-sends:purge', 'employer-applications:purge', 'feedback:purge', 'form-submissions:purge', 'invitations:purge', 'invite-emails:purge', 'memberships:purge', 'password-resets:purge', 'payroll-numbers:purge', 'sessions:purge', 'sign-in-email-changes:purge'], $purges);
    }

    public function test_the_preview_writes_nothing(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->travelTo(now()->addYears(3));   // everything is past its date
        $counts = $this->rowCounts();

        $this->artisan('retention:preview')
            ->expectsOutputToContain('Dry run of the daily retention purges: nothing is deleted.')
            ->expectsOutputToContain('Would delete')
            ->assertSuccessful();

        $this->assertSame($counts, $this->rowCounts());
    }

    private function rowCounts(): array
    {
        return collect(['admin_audit_events', 'alert_problems', 'alert_emails', 'app_errors', 'form_submissions', 'email_sends', 'password_reset_tokens', 'organization_memberships', 'invitations', 'feedback', 'contact_messages', 'merchant_applications', 'merchant_application_events', 'address_lookups', 'sessions', 'cache', 'users'])
            ->filter(fn ($t) => Schema::hasTable($t))
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }
}
