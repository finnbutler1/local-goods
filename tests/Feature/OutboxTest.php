<?php

namespace Tests\Feature;

use App\Enums\EmailSendStatus;
use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Mail\TestEmail;
use App\Models\EmailSend;
use App\Models\User;
use App\Services\Email\Outbox;
use App\Support\EmailHash;
use Aws\Command;
use Aws\Exception\AwsException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/**
 * Outbox is the only place email is sent (ADR 0047 step 10): off unless the
 * mailer is "ses", only after commit, never to a demo, sandbox or judge
 * address, and a failure never breaks the caller.
 */
class OutboxTest extends TestCase
{
    use RefreshDatabase, SendsEmail;

    private function mail(): TestEmail
    {
        return new TestEmail('Dec 18, 2026 9:00 AM');
    }

    public function test_it_sends_once_and_logs_no_address(): void
    {
        $this->emailOn();
        $user = User::factory()->role(Role::PlatformAdmin)->create(['email' => 'ops-person@example.org']);

        $this->assertSame(EmailSendStatus::Sent, app(Outbox::class)->send($this->mail(), $user->email, $user));

        Mail::assertSent(TestEmail::class, fn (TestEmail $m) => $m->hasTo('ops-person@example.org'));
        Mail::assertSentCount(1);
        $row = EmailSend::sole();
        $this->assertSame(EmailSendStatus::Sent, $row->status);
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame(EmailHash::of('OPS-person@example.org '), $row->recipient_hash);
        $this->assertStringNotContainsString('ops-person', json_encode($row->toArray()));
    }

    public function test_off_sends_nothing_and_logs_nothing(): void
    {
        foreach (['log', 'array', null, ''] as $mailer) {
            $this->emailOff((string) $mailer);
            config(['mail.default' => $mailer]);
            $this->assertSame(EmailSendStatus::Off, app(Outbox::class)->send($this->mail(), 'someone@example.org'));
            Mail::assertNothingSent();
        }
        $this->assertSame(0, EmailSend::count());
    }

    public function test_it_refuses_to_send_inside_a_transaction(): void
    {
        $this->emailOn();

        $this->expectException(LogicException::class);
        DB::transaction(fn () => app(Outbox::class)->send($this->mail(), 'someone@example.org'));
    }

    public function test_inside_a_transaction_in_production_it_reports_and_sends_nothing(): void
    {
        $this->emailOn();
        $this->app['env'] = 'production';

        $status = DB::transaction(fn () => app(Outbox::class)->send($this->mail(), 'someone@example.org'));

        $this->assertSame(EmailSendStatus::Failed, $status);
        Mail::assertNothingSent();
    }

    public static function refusedAddresses(): array
    {
        return [
            'demo domain' => ['jordan.rivera@meridianpolicygroup.com'],
            'demo merchant domain' => ['someone@farragutgrind.com'],
            'sandbox' => ['employer@sandbox.invalid'],
            'retired judge' => ['reviewer-4@retired.invalid'],
        ];
    }

    /** @dataProvider refusedAddresses */
    #[DataProvider('refusedAddresses')]
    public function test_demo_and_sandbox_addresses_are_refused(string $address): void
    {
        $this->emailOn();

        $this->assertSame(EmailSendStatus::Refused, app(Outbox::class)->send($this->mail(), $address));
        Mail::assertNothingSent();
        $this->assertSame(EmailSendStatus::Refused, EmailSend::sole()->status);
    }

    public function test_shared_demo_logins_judges_and_removed_logins_are_refused(): void
    {
        $this->emailOn();
        config(['demo.accounts.employee.email' => 'shared-demo@example.org']);
        $judge = User::factory()->create(['role' => Role::Judge, 'reviewer_type' => ReviewerType::ContestJudge, 'email' => 'a-judge@example.org']);
        $removed = User::factory()->role(Role::EmployerAdmin)->create(['email' => 'gone@example.org']);
        $removed->forceFill(['revoked_at' => now()])->save();

        foreach (['shared-demo@example.org', 'a-judge@example.org', 'gone@example.org'] as $address) {
            $this->assertSame(EmailSendStatus::Refused, app(Outbox::class)->send($this->mail(), $address), $address);
        }
        Mail::assertNothingSent();
    }

    public function test_a_failed_send_is_caught_and_logged_without_the_address(): void
    {
        $this->emailOn();
        $aws = new AwsException('Email address is not verified. The following identities failed the check: secret-person@example.org', new Command('SendRawEmail'), ['code' => 'MessageRejected']);
        Mail::shouldReceive('to')->andThrow(new TransportException('Request to AWS SES API failed. Reason: secret-person@example.org', 0, $aws));
        Log::spy();

        $this->assertSame(EmailSendStatus::Failed, app(Outbox::class)->send($this->mail(), 'secret-person@example.org'));

        $this->assertSame(EmailSendStatus::Failed, EmailSend::sole()->status);
        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) {
            $this->assertSame('MessageRejected', $context['error']);
            $this->assertStringNotContainsString('secret-person', $message.json_encode($context));

            return true;
        })->once();
    }

    public function test_the_html_and_text_have_no_images_or_tracking(): void
    {
        $mail = $this->mail();
        $html = $mail->render();
        $this->assertStringContainsString('<html lang="en">', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('unsubscribe', $html, 'Essential email has no unsubscribe link');
        $this->assertStringContainsString('Prototype.', $html);
        $this->assertStringContainsString('Reply to this email to reach us.', $html);
    }

    public function test_from_and_reply_to_default_to_ours(): void
    {
        $config = file_get_contents(config_path('mail.php'));
        $this->assertStringContainsString("env('MAIL_FROM_ADDRESS', 'no-reply@uselocalgoods.com')", $config);
        $this->assertStringContainsString("env('MAIL_FROM_NAME', 'Local Goods')", $config);
        $this->assertStringContainsString("env('MAIL_REPLY_TO_ADDRESS', 'hello@uselocalgoods.com')", $config);
        $this->assertNull(config('mail.reply_to'), 'No global reply_to: each email sets it once');

        config(['mail.local_goods_reply_to' => 'hello@uselocalgoods.com']);
        $this->assertTrue($this->mail()->hasReplyTo('hello@uselocalgoods.com'));
    }
}
