<?php

namespace Tests\Feature;

use App\Enums\EmailCategory;
use App\Enums\Role;
use App\Mail\InviteEmail;
use App\Mail\PasswordResetEmail;
use App\Mail\VerifyEmail;
use App\Models\User;
use App\Services\Email\EmailOptOuts;
use App\Services\Email\EmailVerification;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesEmployerApplications;
use Tests\Concerns\MakesInvitations;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/**
 * No link Local Goods makes, in an email or on a page, carries an email
 * address (ADR 0047 step 10): unsubscribe, confirm-your-email, invite (copy
 * and emailed), password reset and both application status links. Links
 * end up in logs, browser history and forwarded emails; an address in one
 * would leak with them. Raw, lowercased and URL-encoded forms all count.
 */
class NoEmailInUrlsTest extends TestCase
{
    use FakesDcAddresses, MakesApplications, MakesEmployerApplications, MakesInvitations, RefreshDatabase, SendsEmail;

    private const ADDRESS = 'Riley.Person+Tag@Example.org';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function assertNoAddress(string $url, string $what): void
    {
        foreach ([self::ADDRESS, strtolower(self::ADDRESS), rawurlencode(self::ADDRESS), rawurlencode(strtolower(self::ADDRESS)), urlencode(strtolower(self::ADDRESS)), 'riley.person'] as $form) {
            $this->assertStringNotContainsStringIgnoringCase($form, $url, "{$what} carries the address");
        }
    }

    public function test_no_generated_link_carries_an_address(): void
    {
        $this->emailOn();
        $this->fakeDcAddresses();
        $links = [];

        foreach (EmailCategory::cases() as $category) {
            $links['unsubscribe '.$category->value] = EmailOptOuts::unsubscribeUrl($category, self::ADDRESS);
        }

        $user = User::factory()->role(Role::Merchant)->create(['email' => strtolower(self::ADDRESS), 'email_verification_required' => true]);
        $links['confirm your email'] = EmailVerification::link($user);

        $this->post('/forgot-password', ['email' => strtolower(self::ADDRESS)]);
        Mail::assertSent(PasswordResetEmail::class, function (PasswordResetEmail $m) use (&$links) {
            $links['password reset'] = $m->link;

            return true;
        });

        $made = $this->makeInvite($this->hrAdmin(), Role::EmployerAdmin, self::ADDRESS);
        $links['invite copy link'] = $made['link'];
        $links['invite emailed link'] = $made['email_link'];

        [, $links['shop status link']] = $this->apply(['contact_email' => self::ADDRESS]);
        [, $links['employer status link']] = $this->submitEmployerApplication($this->realDistrict(), ['contact_email' => self::ADDRESS]);

        $this->assertSame([], array_keys(array_filter($links, fn ($l) => ! $l)), 'Every link was made');
        $this->assertCount(8, $links);
        foreach ($links as $what => $url) {
            $this->assertNoAddress((string) $url, $what);
        }
    }

    public function test_the_email_bodies_link_only_to_those_urls(): void
    {
        $mails = [
            new InviteEmail('Meridian', 'Employee', 'https://uselocalgoods.com/invite#1.abc', 'soon'),
            new VerifyEmail('https://uselocalgoods.com/email/verify/1/abc?signature=x', 60),
            new PasswordResetEmail('https://uselocalgoods.com/password/new#abc', 30),
        ];
        foreach ($mails as $mail) {
            preg_match_all('/href="([^"]+)"/', $mail->forRecipient(self::ADDRESS)->render(), $m);
            foreach ($m[1] as $href) {
                $this->assertNoAddress(html_entity_decode($href), $mail::class.' link');
            }
        }
    }
}
