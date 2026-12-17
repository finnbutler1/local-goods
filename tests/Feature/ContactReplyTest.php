<?php

namespace Tests\Feature;

use App\Enums\EmailSendStatus;
use App\Enums\Role;
use App\Mail\ContactReplyEmail;
use App\Models\ContactMessage;
use App\Models\ContactReply;
use App\Models\User;
use App\Support\Confirmations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/**
 * Replying from the contact inbox (ADR 0047 step 10): platform admin only,
 * asks "are you sure?", emails once from Local Goods with Reply-To hello@,
 * saves who, when, the text and whether it went, rate-limited, and goes
 * with the message when contact:purge deletes it. Off: no form.
 */
class ContactReplyTest extends TestCase
{
    use RefreshDatabase, SendsEmail;

    private const BODY = 'Thanks for writing. We would be glad to show you a demo next week.';

    private User $admin;

    private ContactMessage $message;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->role(Role::PlatformAdmin)->create(['name' => 'Pat Admin']);
        $this->message = ContactMessage::create(['name' => 'Riley Example', 'email' => 'riley@example.org', 'sender_type' => 'employer', 'message' => 'Could we try Local Goods at our office?']);
        config(['mail.local_goods_reply_to' => 'hello@uselocalgoods.com']);
    }

    private function reply(array $extra = [])
    {
        return $this->actingAs($this->admin)->post(route('admin.contact.reply', $this->message), ['body' => self::BODY, 'confirmed' => Confirmations::REPLY_TO_CONTACT, ...$extra]);
    }

    public function test_a_reply_is_emailed_once_and_saved_with_the_message(): void
    {
        $this->emailOn();
        $this->actingAs($this->admin)->get(route('admin.contact.index'))->assertOk()->assertSee('Send reply')->assertSee('Reply to Riley Example');

        $this->reply()->assertRedirect(route('admin.contact.index').'#contact-message-'.$this->message->id)->assertSessionHas('status');

        Mail::assertSent(ContactReplyEmail::class, fn (ContactReplyEmail $m) => $m->hasTo('riley@example.org') && $m->hasReplyTo('hello@uselocalgoods.com')
            && $m->body === self::BODY && ! str_contains($m->render(), 'Could we try'));
        Mail::assertSentCount(1);
        $reply = ContactReply::sole();
        $this->assertSame($this->admin->id, $reply->replied_by_user_id);
        $this->assertSame(self::BODY, $reply->body);
        $this->assertSame(EmailSendStatus::Sent, $reply->status);
        $this->assertNotNull($this->message->fresh()->read_at);
        $this->actingAs($this->admin)->get(route('admin.contact.index'))->assertSee('data-contact-reply', false)->assertSee('P.A.')->assertSee(self::BODY);
    }

    public function test_it_asks_first_and_checks_the_length(): void
    {
        $this->emailOn();
        $this->actingAs($this->admin)->post(route('admin.contact.reply', $this->message), ['body' => self::BODY])->assertOk()->assertSee('Send this reply to Riley Example?');
        $this->reply(['body' => 'short'])->assertSessionHasErrorsIn('reply-'.$this->message->id, 'body');

        Mail::assertNothingSent();
        $this->assertSame(0, ContactReply::count());
    }

    public function test_only_the_platform_admin_can_reply(): void
    {
        $this->emailOn();
        foreach ([Role::BidAdmin, Role::EmployerAdmin, Role::Merchant, Role::Employee] as $role) {
            $this->actingAs($this->signIn($role))->post(route('admin.contact.reply', $this->message), ['body' => self::BODY, 'confirmed' => Confirmations::REPLY_TO_CONTACT])->assertForbidden();
        }
        Mail::assertNothingSent();
    }

    public function test_it_is_rate_limited(): void
    {
        $this->emailOn();
        foreach (range(1, 10) as $i) {
            $this->reply()->assertRedirect();
        }
        $this->reply()->assertTooManyRequests();
    }

    public function test_email_off_has_no_form_and_refuses(): void
    {
        $this->emailOff();
        $this->actingAs($this->admin)->get(route('admin.contact.index'))->assertOk()->assertDontSee('Send reply')->assertSee('reply from your own mailbox');
        $this->reply()->assertSessionHas('error');
        $this->assertSame(0, ContactReply::count());
        Mail::assertNothingSent();
    }

    public function test_purging_the_message_deletes_its_replies(): void
    {
        $this->emailOn();
        $this->reply();
        $this->message->forceFill(['created_at' => now()->subMonths(13)])->save();

        $this->artisan('contact:purge')->assertSuccessful();

        $this->assertSame(0, ContactReply::count());
    }
}
