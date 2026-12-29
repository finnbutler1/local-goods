<?php

namespace Tests\Feature;

use App\Enums\EmailCategory;
use App\Enums\EmailSendStatus;
use App\Enums\Role;
use App\Mail\EmployerApplicationDeclinedEmail;
use App\Mail\InviteEmail;
use App\Mail\MerchantApplicationDecisionEmail;
use App\Mail\TestEmail;
use App\Models\EmailOptOut;
use App\Models\User;
use App\Services\Email\EmailOptOuts;
use App\Services\Email\Outbox;
use App\Support\EmailHash;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/**
 * Optional email can be turned off (ADR 0047 step 10): with the signed
 * one-click link in each optional email (by a hash of the address, never
 * the address) or on Your account. Essential email always goes.
 */
class EmailOptOutTest extends TestCase
{
    use RefreshDatabase, SendsEmail;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function decision(): MerchantApplicationDecisionEmail
    {
        return new MerchantApplicationDecisionEmail('Kettle & Crumb', true, 'https://uselocalgoods.com/apply/status');
    }

    public function test_optional_email_carries_a_signed_unsubscribe_link_and_headers(): void
    {
        $mail = $this->decision()->forRecipient('owner.person@inbox.test');

        $this->assertNotNull($mail->unsubscribeUrl);
        $this->assertStringNotContainsString('owner.person', $mail->unsubscribeUrl);
        $this->assertStringContainsString('e='.EmailHash::of('owner.person@inbox.test'), $mail->unsubscribeUrl);
        $this->assertStringContainsString('signature=', $mail->unsubscribeUrl);
        $headers = $mail->headers()->text;
        $this->assertSame('<'.$mail->unsubscribeUrl.'>', $headers['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);
        $this->assertStringContainsString('unsubscribe', $mail->render());
        $this->assertSame([], (new TestEmail('now'))->forRecipient('x@inbox.test')->headers()->text, 'Essential email has none');
    }

    public function test_opening_the_link_only_asks_and_the_button_unsubscribes(): void
    {
        $url = EmailOptOuts::unsubscribeUrl(EmailCategory::ApplicationUpdates, 'owner.person@inbox.test');

        $this->get($url)->assertOk()->assertSee('Decisions and questions on an application to join')->assertSee('Unsubscribe');
        $this->assertSame(0, EmailOptOut::count(), 'A link scanner opening it changes nothing');

        $this->post($url)->assertOk()->assertSee('data-unsubscribed', false);
        $this->post($url)->assertOk();
        $this->assertTrue(EmailOptOuts::isOptedOut('Owner.Person@inbox.test', EmailCategory::ApplicationUpdates));
        $this->assertSame(1, EmailOptOut::count(), 'Twice keeps one row');
        $this->assertFalse(EmailOptOuts::isOptedOut('owner.person@inbox.test', EmailCategory::TermsUpdates));
    }

    public function test_a_mail_apps_one_click_post_works_without_a_session_or_csrf_token(): void
    {
        $url = EmailOptOuts::unsubscribeUrl(EmailCategory::TermsUpdates, 'hr.person@inbox.test');

        $this->call('POST', $url, ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertSeeText('Unsubscribed.');
        $this->assertTrue(EmailOptOuts::isOptedOut('hr.person@inbox.test', EmailCategory::TermsUpdates));
    }

    public function test_a_tampered_or_unsigned_link_changes_nothing(): void
    {
        $url = EmailOptOuts::unsubscribeUrl(EmailCategory::ApplicationUpdates, 'owner.person@inbox.test');

        $this->post(str_replace('c=application_updates', 'c=terms_updates', $url))->assertForbidden();
        $this->post(route('email.unsubscribe.store', ['c' => 'terms_updates', 'e' => EmailHash::of('x@inbox.test')]))->assertForbidden();
        $this->assertSame(0, EmailOptOut::count());
    }

    public function test_opted_out_optional_email_is_skipped_and_essential_email_still_goes(): void
    {
        $this->emailOn();
        EmailOptOuts::stop('owner.person@inbox.test', EmailCategory::ApplicationUpdates);
        EmailOptOuts::stop('owner.person@inbox.test', EmailCategory::TermsUpdates);

        $this->assertSame(EmailSendStatus::OptedOut, app(Outbox::class)->send($this->decision(), 'owner.person@inbox.test'));
        $this->assertSame(EmailSendStatus::OptedOut, app(Outbox::class)->send(new EmployerApplicationDeclinedEmail('X', 'https://example.org'), 'owner.person@inbox.test'));
        $this->assertSame(EmailSendStatus::Sent, app(Outbox::class)->send(new InviteEmail('Meridian', 'Employee', 'https://uselocalgoods.com/invite#1.x', 'soon'), 'owner.person@inbox.test'));
        $this->assertSame(EmailSendStatus::Sent, app(Outbox::class)->send(new TestEmail('now'), 'owner.person@inbox.test'));

        Mail::assertNotSent(MerchantApplicationDecisionEmail::class);
        Mail::assertSent(InviteEmail::class, 1);
    }

    public function test_your_account_turns_categories_off_and_on(): void
    {
        $this->emailOn();
        $user = User::factory()->role(Role::Merchant)->create(['email' => 'shop.owner@inbox.test']);
        $this->actingAs($user);

        $this->get(route('account'))->assertOk()->assertSee('Email updates')->assertSee('data-email-category="application_updates"', false);
        $this->post(route('account.email-preferences'), ['categories' => ['terms_updates']])->assertRedirect(route('account').'#email-updates');
        $this->assertTrue(EmailOptOuts::isOptedOut('shop.owner@inbox.test', EmailCategory::ApplicationUpdates));
        $this->assertFalse(EmailOptOuts::isOptedOut('shop.owner@inbox.test', EmailCategory::TermsUpdates));

        $this->post(route('account.email-preferences'), ['categories' => ['application_updates', 'terms_updates', 'payment_updates']]);
        $this->assertSame([], EmailOptOuts::optedOutFor('shop.owner@inbox.test'));
    }

    public function test_demo_logins_judges_and_email_off_get_no_section(): void
    {
        $this->emailOff();
        $user = User::factory()->role(Role::Merchant)->create();
        $this->actingAs($user)->get(route('account'))->assertDontSee('Email updates');
        $this->actingAs($user)->post(route('account.email-preferences'), [])->assertNotFound();

        $this->emailOn();
        config(['demo.accounts.merchant.email' => 'shared.shop@inbox.test']);
        $shared = User::factory()->role(Role::Merchant)->create(['email' => 'shared.shop@inbox.test']);
        $this->actingAs($shared)->get(route('account'))->assertDontSee('Email updates');
        $this->actingAs($shared)->post(route('account.email-preferences'), [])->assertNotFound();
    }
}
