<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Controllers\SecurityController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DuringJudging;
use Tests\TestCase;

class SecurityPageTest extends TestCase
{
    use DuringJudging, RefreshDatabase;

    public function test_page_is_public_and_has_every_group_and_the_not_done_list(): void
    {
        $r = $this->get('/security')->assertOk()->assertSee('Security &amp; Trust', false);

        foreach (['Money', 'Access', 'Data', 'AI', 'Infrastructure'] as $title) {
            $r->assertSee($title);
        }
        $r->assertSee("What's not done yet", false);
        $r->assertSee('No independent security review or penetration test.');
        $r->assertSee('SPF and DMARC');
    }

    public function test_it_gives_the_security_email_and_links_nowhere_to_the_private_repository(): void
    {
        $r = $this->get('/security')->assertOk();

        $r->assertSee('href="mailto:security@uselocalgoods.com"', false);
        $this->assertStringNotContainsString('github.com', $r->getContent());
        $this->assertStringNotContainsString('butlerf@cua.edu', $r->getContent());
    }

    public function test_two_step_sign_in_is_listed_under_access_not_as_missing(): void
    {
        $this->assertNotContains('No two-factor sign-in.', SecurityController::NOT_DONE);
        $access = array_column(SecurityController::GROUPS['access']['items'], 0);
        $this->assertNotEmpty(array_filter($access, fn (string $item) => str_starts_with($item, 'Two-step sign-in is required for staff accounts')));

        $this->get('/security')->assertOk()
            ->assertSee('Two-step sign-in is required for staff accounts')
            ->assertSee('Lines are never edited, and only Local Goods can read it.')
            ->assertSee('Sign-ins and downloads are deleted after 12 months.')
            ->assertDontSee('No two-factor sign-in.');
    }

    public function test_it_states_the_payment_methods_and_the_dispute_gap(): void
    {
        $r = $this->get('/security')->assertOk();

        $r->assertSee('Apple Pay or Google Pay through Stripe Checkout');
        $r->assertSee('Bank debits and other delayed payment methods are deliberately switched off');
        $r->assertSee('payment_intent.succeeded');
        $r->assertSee('app/Services/Payments/StripeCheckout.php');
        $r->assertSee('app/Services/Payments/StripeWebhookHandler.php');
        $r->assertSee("A card dispute is recorded automatically, but a person answers it in Stripe. Returned bank payments aren't handled (test mode only).");
    }

    public function test_every_cited_file_exists(): void
    {
        foreach (SecurityController::GROUPS as $group) {
            foreach ($group['items'] as [, , $path]) {
                foreach ((array) $path as $file) {
                    $this->assertFileExists(base_path($file), "Cited on /security: $file");
                }
            }
        }
    }

    /** With the employer platform fee off or on (ADR 0042): the page names no fee either way, so it is never out of date. */
    public function test_no_guarantees_and_no_figures(): void
    {
        foreach ([false, true] as $on) {
            config(['payments.employer_platform_fee_enabled' => $on]);
            $text = strip_tags($this->get('/security')->getContent());

            $this->assertDoesNotMatchRegularExpression('/\b(unhackable|bank-grade|military-grade|impenetrable|guarantee[ds]?|100% secure|completely secure)\b/i', $text);
            $this->assertDoesNotMatchRegularExpression('/\$\s?\d|\d\s?%/', $text);
            $this->assertDoesNotMatchRegularExpression('/\bfees?\b/i', $text);
        }
    }

    /** Inline styles are "blocked" only while the browser is really told to block them (ADR 0057). */
    public function test_it_says_inline_styles_are_blocked_only_while_they_are(): void
    {
        $page = $this->get('/security')->assertSee('inline styles are blocked');
        $this->assertStringNotContainsString("'unsafe-inline'", (string) $page->headers->get('Content-Security-Policy'));

        foreach (['security.csp_strict_styles', 'security.csp_enforce'] as $switch) {
            config([$switch => false]);
            $this->get('/security')->assertDontSee('inline styles are blocked')->assertSee('Inline styles are allowed at the moment.');
            config([$switch => true]);
        }
    }

    public function test_signed_in_people_can_open_it_too(): void
    {
        $judge = User::factory()->role(Role::Judge)->create();
        $this->actingAs($judge)->get('/security')->assertOk();
    }

    public function test_footer_links_to_it_from_the_public_pages(): void
    {
        foreach (['/', '/security', '/who-does-what'] as $page) {
            $this->get($page)->assertSee('href="'.route('security').'"', false)->assertSee('Security &amp; Trust', false);
        }
    }
}
