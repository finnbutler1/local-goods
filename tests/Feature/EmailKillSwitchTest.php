<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Controllers\SecurityController;
use App\Models\ContactMessage;
use App\Models\EmailSend;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesInvitations;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/**
 * The kill switch (ADR 0047 step 10): unless MAIL_MAILER is exactly "ses",
 * every page reads as it did before email existed and nothing is emailed or
 * logged. With it on, the same pages say what is emailed.
 */
class EmailKillSwitchTest extends TestCase
{
    use MakesInvitations, RefreshDatabase, SendsEmail;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public static function offMailers(): array
    {
        return ['log' => ['log'], 'array' => ['array'], 'unset' => [''], 'smtp' => ['smtp'], 'ses-v2' => ['ses-v2']];
    }

    #[DataProvider('offMailers')]
    public function test_off_every_page_reads_as_before_and_nothing_is_sent(string $mailer): void
    {
        $this->emailOff($mailer);

        $this->get('/login')->assertSee('Contact the admin to reset your password.')->assertDontSee('Forgot password?');
        $this->get(route('apply'))->assertSee('We send no email.');
        $this->get(route('who-does-what'))->assertSee('No email sending in the prototype.');
        $this->get(route('security'))->assertSee('The demo has no email service');
        $this->assertSame(SecurityController::GROUPS, SecurityController::groups());

        $made = $this->makeInvite($this->hrAdmin(), Role::Employee, 'wren.new@inbox.test');
        $this->get(route('employer.dashboard'))->assertDontSee('data-email-verification-banner', false);
        $this->get(route('account'))->assertDontSee('Email updates');
        $this->get(route('account.data'))->assertDontSee('Emails we sent you');
        auth()->logout();
        $this->openInvite($made['key']);
        $this->get(route('invite.show'))->assertSee('We can&#039;t check that it&#039;s yours yet', false);

        ContactMessage::create(['name' => 'Riley Example', 'email' => 'riley@inbox.test', 'sender_type' => 'employer', 'message' => 'Hello there, a fake message.']);
        $this->actingAs(User::factory()->role(Role::PlatformAdmin)->create())->get(route('admin.contact.index'))
            ->assertSee('Nothing is emailed: reply from your own mailbox.')->assertDontSee('Send reply');

        Mail::assertNothingSent();
        $this->assertSame(0, EmailSend::count());
        $this->assertNull($made['email_link'] ?? null);
    }

    public function test_on_the_same_pages_say_what_is_emailed(): void
    {
        $this->emailOn();

        $this->get('/login')->assertSee('Forgot password?');
        $this->get(route('apply'))->assertSee('We send a link to confirm it, and email you when there is a decision.')->assertDontSee('We send no email.');
        $this->get(route('who-does-what'))->assertDontSee('No email sending in the prototype.');
        $this->get(route('security'))->assertDontSee('The demo has no email service')->assertSee('through Amazon SES');

        $made = $this->makeInvite($this->hrAdmin(), Role::Employee, 'wren.new@inbox.test');
        $this->get(route('account'))->assertSee('Email updates');
        $this->get(route('account.data'))->assertSee('Emails we sent you');
        auth()->logout();
        $this->openInvite($made['key']);
        $this->get(route('invite.show'))->assertSee('We&#039;ll email you a link to confirm it&#039;s yours.', false);
    }
}
