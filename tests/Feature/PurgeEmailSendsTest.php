<?php

namespace Tests\Feature;

use App\Enums\EmailSendStatus;
use App\Enums\EmailType;
use App\Models\EmailSend;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The send log goes after 90 days, expired reset links after 30 minutes (ADR 0047 step 10). Counts only. */
class PurgeEmailSendsTest extends TestCase
{
    use RefreshDatabase;

    private function send(int $daysAgo): EmailSend
    {
        return EmailSend::create(['type' => EmailType::Test, 'recipient_hash' => str_repeat('a', 64), 'status' => EmailSendStatus::Sent, 'created_at' => now()->subDays($daysAgo)]);
    }

    public function test_send_log_rows_go_after_90_days_and_dry_run_only_counts(): void
    {
        $old = $this->send(91);
        $kept = $this->send(89);

        $this->artisan('email-sends:purge', ['--dry-run' => true])->expectsOutput('Would delete 1 email send-log row(s) older than 90 days.')->assertSuccessful();
        $this->assertSame(2, EmailSend::count());

        $this->artisan('email-sends:purge')->expectsOutput('Deleted 1 email send-log row(s) older than 90 days.')->assertSuccessful();
        $this->assertNull(EmailSend::find($old->id));
        $this->assertNotNull(EmailSend::find($kept->id));
    }

    public function test_expired_reset_links_go(): void
    {
        DB::table('password_reset_tokens')->insert([
            ['email' => 'old@example.org', 'token' => 'scrambled-old-fake', 'created_at' => now()->subMinutes(31)],
            ['email' => 'new@example.org', 'token' => 'scrambled-new-fake', 'created_at' => now()->subMinutes(5)],
        ]);

        $this->artisan('password-resets:purge', ['--dry-run' => true])->expectsOutput('Would delete 1 expired password reset link(s).');
        $this->artisan('password-resets:purge')->expectsOutput('Deleted 1 expired password reset link(s).');

        $this->assertSame(['new@example.org'], DB::table('password_reset_tokens')->pluck('email')->all());
    }
}
