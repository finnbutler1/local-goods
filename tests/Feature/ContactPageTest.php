<?php

namespace Tests\Feature;

use App\Enums\ContactSenderType;
use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Http\Controllers\ContactController;
use App\Models\ContactMessage;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/**
 * The public Contact page: the form saves a message (with any UTM values from
 * the page's URL) and sends no email; the honeypot, the timing check, the
 * rate limit and validation turn bad submissions away; every public page
 * links to it; inside a sandbox it explains it isn't available there.
 */
class ContactPageTest extends TestCase
{
    use DuringJudging, RefreshDatabase, UsesSandboxes;

    /** @return array<string, string> */
    private function valid(array $overrides = []): array
    {
        return array_merge([
            ContactController::STARTED => ContactController::startedToken(),
            'name' => 'Avery Example',
            'email' => 'avery@example.com',
            'organisation' => 'Example Law LLP',
            'sender_type' => ContactSenderType::Employer->value,
            'message' => "We'd like to try Local Goods for 200 staff.",
        ], $overrides);
    }

    /** Sends the form a few seconds after it was shown, as a person would. */
    private function send(array $data): TestResponse
    {
        $this->travel(ContactController::MIN_SECONDS + 2)->seconds();

        return $this->post(route('contact.store'), $data);
    }

    public function test_the_page_shows_the_form_with_labels_hints_privacy_note_and_one_email_address(): void
    {
        $html = $this->get(route('contact'))->assertOk()
            ->assertSee('<h1 class="page-title">Contact</h1>', false)
            ->assertSee('for="contact-name"', false)->assertSee('for="contact-email"', false)
            ->assertSee('for="contact-organisation"', false)->assertSee('for="contact-sender_type"', false)
            ->assertSee('for="contact-message"', false)
            ->assertSee('id="contact-email-hint"', false)
            ->assertSee('data-busy="Sending your message…"', false)
            ->assertSee('name="'.ContactController::HONEYPOT.'"', false)
            ->assertSee('name="'.ContactController::STARTED.'"', false)
            ->assertSee('data-privacy-note', false)
            ->assertSee('deleted after 12 months')
            ->getContent();

        // The only email address on the page is the small mailto under the form.
        preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', strip_tags(str_replace('<wbr>', '', $html)), $emails);
        $this->assertSame(['hello@uselocalgoods.com'], array_values(array_unique($emails[0])));
        $this->assertSame(1, substr_count($html, 'href="mailto:'));
        $this->assertStringContainsString('href="mailto:hello@uselocalgoods.com"', $html);
    }

    public function test_a_valid_message_is_saved_and_the_form_comes_back_empty_with_a_success_message(): void
    {
        Mail::fake();
        Notification::fake();

        $this->send($this->valid())->assertRedirect(route('contact'))->assertSessionHas('status', ContactController::SENT);

        $message = ContactMessage::sole();
        $this->assertSame('Avery Example', $message->name);
        $this->assertSame('avery@example.com', $message->email);
        $this->assertSame('Example Law LLP', $message->organisation);
        $this->assertSame(ContactSenderType::Employer, $message->sender_type);
        $this->assertSame("We'd like to try Local Goods for 200 staff.", $message->message);
        $this->assertNull($message->read_at);
        $this->assertNull($message->utm_source);

        $this->get(route('contact'))->assertOk()
            ->assertSee('data-contact-sent', false)
            ->assertSee(ContactController::SENT)
            ->assertDontSee('Avery Example')->assertDontSee('avery@example.com');

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
    }

    public function test_the_organisation_is_optional(): void
    {
        $this->send($this->valid(['organisation' => '']))->assertSessionHasNoErrors();

        $this->assertNull(ContactMessage::sole()->organisation);
    }

    public function test_utm_values_from_the_page_url_are_carried_into_the_form_and_stored(): void
    {
        $this->get(route('contact', ['utm_source' => 'newsletter', 'utm_medium' => 'email', 'utm_campaign' => 'fall-2026']))->assertOk()
            ->assertSee('name="utm_source" value="newsletter"', false)
            ->assertSee('name="utm_medium" value="email"', false)
            ->assertSee('name="utm_campaign" value="fall-2026"', false);

        $this->send($this->valid(['utm_source' => 'newsletter', 'utm_medium' => 'email', 'utm_campaign' => 'fall-2026']));

        $message = ContactMessage::sole();
        $this->assertSame(['newsletter', 'email', 'fall-2026'], [$message->utm_source, $message->utm_medium, $message->utm_campaign]);
    }

    public function test_odd_utm_values_are_dropped_not_stored(): void
    {
        $this->get(route('contact', ['utm_source' => '<script>x</script>']))->assertOk()->assertDontSee('name="utm_source"', false);

        $this->send($this->valid(['utm_source' => '<b>bold</b>', 'utm_medium' => str_repeat('a', 101), 'utm_campaign' => ['array']]));

        $message = ContactMessage::sole();
        $this->assertNull($message->utm_source);
        $this->assertNull($message->utm_medium);
        $this->assertNull($message->utm_campaign);
    }

    public function test_a_filled_honeypot_looks_like_success_but_stores_nothing(): void
    {
        $this->send($this->valid([ContactController::HONEYPOT => 'https://spam.example']))
            ->assertRedirect(route('contact'))->assertSessionHas('status', ContactController::SENT);

        $this->assertSame(0, ContactMessage::count());
    }

    public function test_a_form_sent_too_quickly_looks_like_success_but_stores_nothing(): void
    {
        $this->post(route('contact.store'), $this->valid())
            ->assertRedirect(route('contact'))->assertSessionHas('status', ContactController::SENT);

        $this->assertSame(0, ContactMessage::count());
    }

    public function test_a_missing_tampered_or_expired_timing_token_is_refused(): void
    {
        foreach ([
            'missing' => '',
            'tampered' => 'not-a-real-token',
            'not a time' => Crypt::encryptString('soon'),
        ] as $case => $token) {
            $this->send($this->valid([ContactController::STARTED => $token]))
                ->assertSessionHasErrors(['form' => ContactController::FORM_EXPIRED]);
        }

        $token = ContactController::startedToken();
        $this->travel(ContactController::MAX_SECONDS + 1)->seconds();
        $this->post(route('contact.store'), $this->valid([ContactController::STARTED => $token]))
            ->assertSessionHasErrors('form');

        $this->assertSame(0, ContactMessage::count());
    }

    public function test_validation_refuses_bad_input_and_shows_errors_by_each_field_and_a_summary(): void
    {
        $bad = $this->valid([
            'name' => '',
            'email' => 'not-an-email',
            'organisation' => str_repeat('o', 151),
            'sender_type' => 'robot',
            'message' => 'short',
        ]);
        $this->travel(ContactController::MIN_SECONDS + 2)->seconds();
        $this->from(route('contact'))->post(route('contact.store'), $bad)->assertRedirect(route('contact'))
            ->assertSessionHasErrors(['name', 'email', 'organisation', 'sender_type', 'message']);
        $this->assertSame(0, ContactMessage::count());

        $html = $this->from(route('contact'))->followingRedirects()->post(route('contact.store'), $bad)->assertOk()
            ->assertSee('data-error-summary', false)
            ->assertSee('Your message wasn&#039;t sent. Please fix these 5 things', false)
            ->assertSee('href="#contact-email"', false)
            ->assertSee('id="contact-email-error"', false)
            ->getContent();

        foreach (['name', 'email', 'organisation', 'sender_type', 'message'] as $field) {
            $this->assertMatchesRegularExpression('/id="contact-'.$field.'"[^>]*aria-invalid="true"/s', $html, "{$field} is marked invalid");
        }
        // What was typed comes back, so nothing has to be typed again.
        $this->assertStringContainsString('value="not-an-email"', $html);
    }

    public function test_too_long_values_are_refused(): void
    {
        $this->send($this->valid(['name' => str_repeat('n', 101), 'email' => str_repeat('e', 250).'@example.com', 'message' => str_repeat('m', 2001)]))
            ->assertSessionHasErrors(['name', 'email', 'message']);

        $this->assertSame(0, ContactMessage::count());
    }

    public function test_html_is_stored_as_plain_text_and_never_rendered(): void
    {
        $this->send($this->valid(['message' => '<script>alert(1)</script> Hello there']));
        $this->assertSame('<script>alert(1)</script> Hello there', ContactMessage::sole()->message);

        $this->actingAs(User::factory()->role(Role::PlatformAdmin)->create());
        $this->get(route('admin.contact.index'))->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_a_visitor_can_send_five_messages_in_ten_minutes_then_is_slowed_down(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('contact.store'), $this->valid([ContactController::STARTED => Crypt::encryptString((string) now()->subMinute()->getTimestamp())]))
                ->assertRedirect(route('contact'));
        }

        $this->post(route('contact.store'), $this->valid())->assertStatus(429);
        $this->assertSame(5, ContactMessage::count());
    }

    public function test_a_judge_sees_the_form_read_only_and_cannot_send_it(): void
    {
        $this->seed(DatabaseSeeder::class);
        $judge = User::factory()->role(Role::Judge)->create(['reviewer_type' => ReviewerType::Public]);

        $this->actingAs($judge)->get(route('contact'))->assertOk()
            ->assertSee('id="contact-read-only"', false)
            ->assertSee('<fieldset class="contents" disabled', false);

        $this->actingAs($judge)->post(route('contact.store'), $this->valid())->assertForbidden();
        $this->assertSame(0, ContactMessage::count());
    }

    public function test_every_public_page_links_to_contact_in_the_header_and_footer(): void
    {
        $this->seed(DatabaseSeeder::class);
        $href = 'href="'.route('contact').'"';

        foreach (['/', '/security', '/coming-next', '/projection', '/district', '/who-does-what', '/eval', '/apply', '/contact'] as $page) {
            $html = $this->get($page)->assertOk()->getContent();
            $header = Str::between($html, '<header', '</header>');
            $footer = Str::after($html, '<footer');

            $this->assertStringContainsString($href, $header, "{$page}: Contact in the header");
            $this->assertStringContainsString($href, $footer, "{$page}: Contact in the footer");
        }

        $this->get('/login')->assertOk()->assertSee($href, false);
    }

    public function test_signed_in_pages_link_to_contact_in_the_footer(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::factory()->role(Role::PlatformAdmin)->create());

        $html = $this->get(route('business-model'))->assertOk()->getContent();
        $this->assertStringContainsString('href="'.route('contact').'"', Str::after($html, '<footer'));
    }

    public function test_inside_a_sandbox_the_contact_page_says_it_is_not_available_and_offers_the_live_site(): void
    {
        $this->setUpSandboxes();
        $this->startSandbox();

        $this->sandboxGet('/contact')->assertNotFound()
            ->assertSee("Contact isn't available in the sandbox", false)
            ->assertSee('Exit to the live site')
            ->assertSee('href="mailto:hello@uselocalgoods.com"', false);

        $this->sandboxPost('/contact', $this->valid())->assertNotFound()->assertSee("Contact isn't available in the sandbox", false);
        $this->assertSame(0, ContactMessage::count());
    }
}
