<?php

namespace Tests\Feature;

use App\Enums\ContactSenderType;
use App\Enums\EmailSendStatus;
use App\Enums\Role;
use App\Http\Controllers\ContactController;
use App\Mail\ContactReplyEmail;
use App\Mail\PasswordResetEmail;
use App\Models\ContactMessage;
use App\Models\District;
use App\Models\EmployerApplication;
use App\Models\Invitation;
use App\Models\MerchantApplication;
use App\Models\User;
use App\Services\Email\Outbox;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\SentMessage;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesEmployerApplications;
use Tests\Concerns\MakesInvitations;
use Tests\TestCase;

/**
 * Typed email addresses. Every public form refuses, quickly, an address with
 * a line break, a quoted name, a comment or too many characters, and none of
 * them reaches an email. Normal addresses still work. Email is "on" with a
 * mailer that keeps the finished message, so recipients and headers are read
 * from what would really be sent.
 */
class TypedEmailAddressTest extends TestCase
{
    use FakesDcAddresses, MakesApplications, MakesEmployerApplications, MakesInvitations, RefreshDatabase;

    private const PASSWORD = 'a-long-fake-password-for-tests';

    /** Far above a normal answer (milliseconds), far below a stuck one. */
    private const QUICK_SECONDS = 3.0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();
        config(['employer_signup.enabled' => true, 'mail.default' => 'ses', 'mail.mailers.ses' => ['transport' => 'array']]);
        Mail::purge('ses');
    }

    /** @return list<SentMessage> */
    private function sent(): array
    {
        return Mail::mailer('ses')->getSymfonyTransport()->messages()->all();
    }

    /** @return array<string, string> */
    private static function hostile(): array
    {
        return [
            'a line break and a header' => "pat@inbox.test\r\nBcc: extra@inbox.test",
            'a line feed and a header' => "pat@inbox.test\nBcc: extra@inbox.test",
            'a second recipient' => 'pat@inbox.test,extra@inbox.test',
            'a line break in a quoted name' => "\"pat\r\nBcc: extra\"@inbox.test",
            'a folded line break in a quoted name' => "\"pat\r\n extra\"@inbox.test",
            'a line break in a comment' => "pat(x\r\ny)@inbox.test",
            'a line break in a domain in brackets' => "pat@[127.0.0.1\r\nx]",
            'a quoted name' => '"pat extra"@inbox.test',
            'a quoted name holding an address' => '"extra@inbox.test"@inbox.test',
            'a comment' => 'pat(hello)@inbox.test',
            'a comment after the domain' => 'pat@inbox.test(hello)',
            'a domain in brackets' => 'pat@[127.0.0.1]',
            'a display name' => 'Pat <pat@inbox.test>',
            'a hidden character' => "pat\u{200B}@inbox.test",
            '255 characters' => str_repeat('a', 60).'@'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.'.str_repeat('d', 60).'.'.str_repeat('e', 6).'.test',
            'a very long name' => str_repeat('a', 200000).'@inbox.test',
            'a very long domain in other letters' => 'pat@'.str_repeat('ü', 200000).'.test',
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function publicForms(): array
    {
        return ['contact' => ['contact'], 'shop application' => ['shop'], 'employer application' => ['employer'],
            'forgot password' => ['forgot'], 'choose a password' => ['choose'], 'the older reset page' => ['reset'],
            'invite' => ['invite'], 'login' => ['login']];
    }

    private function sendForm(string $form, string $email): TestResponse
    {
        $password = ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];

        switch ($form) {
            case 'contact':
                $started = ContactController::startedToken();
                $this->travel(ContactController::MIN_SECONDS + 2)->seconds();

                return $this->post(route('contact.store'), [ContactController::STARTED => $started, 'name' => 'Avery Example', 'email' => $email,
                    'sender_type' => ContactSenderType::Employer->value, 'message' => 'We would like to try Local Goods.']);
            case 'shop':
                return $this->post('/apply', [...$this->applicationData(['contact_email' => $email]), 'prototype' => '1']);
            case 'employer':
                $district = District::where('slug', 'gt-real')->first() ?? $this->realDistrict();

                return $this->post(route('employers.apply.store'), $this->employerApplyPost($district, ['contact_email' => $email]));
            case 'forgot':
                return $this->post('/forgot-password', ['email' => $email]);
            case 'choose':
                return $this->post(route('password.choose.store'), ['token' => str_repeat('a', 64), 'email' => $email, ...$password]);
            case 'reset':
                return $this->post('/reset-password', ['token' => str_repeat('a', 64), 'email' => $email, ...$password]);
            case 'invite':
                return $this->post(route('invite.accept'), ['name' => 'Wren Okafor', 'email' => $email, ...$password]);
            default:
                return $this->post('/login', ['email' => $email, 'password' => self::PASSWORD]);
        }
    }

    #[DataProvider('publicForms')]
    public function test_a_public_form_refuses_a_malformed_address_quickly_and_sends_nothing(string $form): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        if ($form === 'invite') {
            $made = $this->makeInvite($this->hrAdmin(), email: 'wren.new@inbox.test');
            auth()->logout();
            $this->openInvite($made['key']);
        }
        $before = [User::count(), ContactMessage::count(), MerchantApplication::count(), EmployerApplication::count(), count($this->sent())];
        $field = in_array($form, ['shop', 'employer'], true) ? 'contact_email' : 'email';

        foreach (self::hostile() as $what => $email) {
            $start = microtime(true);
            $response = $this->sendForm($form, $email);
            $this->assertLessThan(self::QUICK_SECONDS, microtime(true) - $start, "{$form}: {$what} took too long");

            if ($form === 'choose') {
                $response->assertStatus(422);
            } else {
                $this->assertSame(302, $response->getStatusCode(), "{$form}: {$what}");
                $response->assertSessionHasErrors($field);
                session()->forget('errors');
            }
            $this->assertGuest();
        }

        $this->assertSame($before, [User::count(), ContactMessage::count(), MerchantApplication::count(), EmployerApplication::count(), count($this->sent())]);
    }

    public function test_the_sign_in_limit_still_counts_and_a_very_long_address_is_refused_quickly_with_it_on(): void
    {
        $start = microtime(true);
        $this->post('/login', ['email' => str_repeat('ü', 200000).'@inbox.test', 'password' => self::PASSWORD])->assertSessionHasErrors('email');
        $this->assertLessThan(self::QUICK_SECONDS, microtime(true) - $start);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'nobody@inbox.test', 'password' => self::PASSWORD]);
        }
        $this->post('/login', ['email' => 'nobody@inbox.test', 'password' => self::PASSWORD])->assertStatus(429);
    }

    /** @return array<string, array{0: string}> */
    public static function normalAddresses(): array
    {
        return ['plain' => ['avery@inbox.test'], 'dots, a plus and an apostrophe' => ["pat.o'neil+shop@mail.inbox.test"],
            'capitals, digits and dashes' => ['Avery_99-x@my-shop.inbox.test'], 'a domain in other letters' => ['avery@bücher-inbox.test'],
            'a long one' => [str_repeat('a', 64).'@'.str_repeat('b', 60).'.inbox.test']];
    }

    #[DataProvider('normalAddresses')]
    public function test_a_normal_address_still_works(string $email): void
    {
        $this->sendForm('contact', $email)->assertSessionHasNoErrors();
        $this->assertSame($email, ContactMessage::sole()->email);
        $this->sendForm('shop', $email)->assertOk();
        $this->assertSame(mb_strtolower($email), MerchantApplication::where('is_sample', false)->sole()->contact_email);
        $this->sendForm('employer', $email)->assertOk();
        $this->assertSame(1, EmployerApplication::count());

        // The shop's confirmation link (ADR 0058), to that address only.
        $this->assertOnlyRecipient(mb_strtolower($email));
        $this->assertSame(EmailSendStatus::Sent, $this->reply($email));
        $this->assertOnlyRecipient($email, 2);
    }

    public function test_forgot_password_writes_to_the_saved_address_only(): void
    {
        $user = User::factory()->create(['email' => 'real.person@inbox.test']);

        $this->sendForm('forgot', 'Real.Person@inbox.test')->assertSessionHasNoErrors();

        $this->assertOnlyRecipient($user->email);
        $this->assertStringContainsString((new PasswordResetEmail('x', 30))->envelope()->subject, $this->sent()[0]->getOriginalMessage()->getSubject());
    }

    /** Even if a malformed address were already saved, the one place that sends email refuses it. */
    public function test_a_saved_malformed_address_never_reaches_an_email(): void
    {
        foreach (self::hostile() as $what => $email) {
            $this->assertSame(EmailSendStatus::Refused, $this->reply($email), $what);
        }
        $this->assertSame([], $this->sent());
    }

    public function test_an_invite_can_not_be_made_for_a_malformed_address(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->hrAdmin();
        $row = $this->rosterRow();
        foreach (self::hostile() as $what => $email) {
            $this->post(route('employer.invitations.store'), ['role' => Role::Employee->value, 'email' => $email, 'employee_id' => $row->id]);
            $this->assertSame(0, Invitation::count(), $what);
        }
        $this->assertSame([], $this->sent());
    }

    private function reply(string $to): EmailSendStatus
    {
        return app(Outbox::class)->send(new ContactReplyEmail(name: 'Avery', body: 'Thank you for writing.', wroteOn: 'December 1, 2026'), $to);
    }

    /** The newest of $count messages: one recipient in the envelope and the To line, and no Cc or Bcc. */
    private function assertOnlyRecipient(string $email, int $count = 1): void
    {
        $messages = $this->sent();
        $this->assertCount($count, $messages);
        $newest = $messages[$count - 1];
        $message = $newest->getOriginalMessage();
        $this->assertSame([$email], array_map(fn ($a) => $a->getAddress(), $newest->getEnvelope()->getRecipients()));
        $this->assertSame([$email], array_map(fn ($a) => $a->getAddress(), $message->getTo()));
        $this->assertSame([], [...$message->getCc(), ...$message->getBcc()]);
        $this->assertSame(1, preg_match_all('/^To:/mi', $message->getPreparedHeaders()->toString()));
        $this->assertDoesNotMatchRegularExpression('/^(Cc|Bcc):/mi', $message->getPreparedHeaders()->toString());
    }
}
