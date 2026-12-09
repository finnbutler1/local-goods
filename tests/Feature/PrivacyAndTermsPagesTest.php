<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Services\Sandbox\Sandbox;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/**
 * The public Privacy Policy (/privacy) and Terms (/terms): open signed out,
 * one shared "Last updated" date, linked from every footer, named services and
 * every cookie / storage key listed (checked against the list below, so a new
 * key fails this test until the policy is updated), and the consent line on
 * the four forms. The accessibility sweep covers both pages automatically
 * (AccessibilityTest, ResponsiveTablesTest).
 */
class PrivacyAndTermsPagesTest extends TestCase
{
    use DuringJudging, RefreshDatabase, UsesSandboxes;

    /** Every cookie and browser-storage key the app sets. Add new ones here AND to the policy. */
    private const KEYS = [
        'XSRF-TOKEN',
        'lg_sandbox',
        'lg_sandbox_session',
        'lg-theme',
        'lg-order-sound',
        'lg-sale-alert-cursor',
        'lg-sale-alert-own',
    ];

    private const SERVICES = ['Stripe', 'Anthropic', 'Amazon Web Services', 'DC GIS', 'Cloudflare'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function text(string $uri): string
    {
        $html = $this->get($uri)->assertOk()->getContent();

        return preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<wbr>', '', $html)), ENT_QUOTES));
    }

    public function test_both_pages_open_signed_out_with_the_one_last_updated_date(): void
    {
        config(['localgoods.policies_updated' => '2027-03-04']);

        foreach (['/privacy', '/terms'] as $uri) {
            $this->get($uri)->assertOk()->assertSee('data-last-updated', false)->assertSee('March 4, 2027');
        }
    }

    public function test_the_date_is_not_hardcoded_in_the_views(): void
    {
        foreach (['privacy', 'terms'] as $view) {
            $this->assertDoesNotMatchRegularExpression('/20\d\d-\d\d-\d\d|(January|February|March|April|May|June|July|August|September|October|November|December) \d/', file_get_contents(resource_path("views/legal/{$view}.blade.php")));
        }
    }

    public function test_the_privacy_page_names_all_five_services_and_the_contact_address(): void
    {
        $text = $this->text('/privacy');

        foreach (self::SERVICES as $service) {
            $this->assertStringContainsString($service, $text);
        }
        $this->assertStringContainsString('We do not sell data', $text);
        $this->assertStringContainsString('hello@uselocalgoods.com', $text);
        $this->assertStringContainsString('Claude Code', $text);
        $this->assertStringContainsString('12 months', $text);
        $this->assertStringContainsString('30 days', $text);
        $this->assertStringContainsString('24 hours', $text);
        $this->assertStringContainsString('TODO(retention)', $text);
    }

    public function test_the_privacy_page_lists_every_cookie_and_storage_key(): void
    {
        $text = $this->text('/privacy');

        foreach ([...self::KEYS, config('session.cookie')] as $key) {
            $this->assertStringContainsString($key, $text, "Privacy Policy does not list {$key}");
        }
    }

    public function test_the_key_list_covers_every_key_the_code_uses(): void
    {
        $this->assertSame('lg_sandbox', Sandbox::COOKIE);
        $this->assertSame('lg_sandbox_session', Sandbox::SESSION_COOKIE);

        $found = [];
        $files = [...File::allFiles(resource_path('js')), ...File::allFiles(resource_path('views'))];
        foreach ($files as $file) {
            if (preg_match_all('/[\'"](lg-[a-z][a-z-]*[a-z])[\'"]/', file_get_contents($file->getPathname()), $m)) {
                array_push($found, ...$m[1]);
            }
        }

        $this->assertSame([], array_values(array_diff(array_unique($found), self::KEYS)), 'A new browser-storage key needs a row in the Privacy Policy and in KEYS.');
    }

    public function test_the_pages_do_not_name_the_bid_director(): void
    {
        foreach (['/privacy', '/terms'] as $uri) {
            $this->assertStringNotContainsStringIgnoringCase('Maggitti', $this->text($uri));
            $this->assertStringNotContainsStringIgnoringCase('Downtown Visions', $this->text($uri));
        }
    }

    public function test_the_terms_cover_fees_ai_review_and_no_automatic_charges(): void
    {
        $text = $this->text('/terms');

        foreach (['no warranty', 'Employer platform fee', 'BID program fee', 'Nothing renews or charges automatically', 'How to stop', 'Refunds', 'held payment to be reviewed', 'test mode'] as $phrase) {
            $this->assertStringContainsStringIgnoringCase($phrase, $text);
        }
    }

    public function test_the_footer_links_are_on_public_and_signed_in_pages(): void
    {
        foreach (['/', '/login', '/contact', '/security', '/privacy', '/terms'] as $uri) {
            $html = $this->get($uri)->assertOk()->getContent();
            $this->assertStringContainsString('href="'.route('privacy').'"', $html, $uri);
            $this->assertStringContainsString('href="'.route('terms').'"', $html, $uri);
            $this->assertStringContainsString('Built with AI tools (Claude Code)', $html, $uri);
        }

        foreach ([Role::Employee, Role::Merchant, Role::EmployerAdmin, Role::BidAdmin, Role::PlatformAdmin] as $role) {
            $html = $this->actingAs($this->signIn($role))->get(match ($role) {
                Role::Employee => '/employee', Role::Merchant => '/merchant', Role::EmployerAdmin => '/employer',
                Role::BidAdmin => '/bid-admin', default => '/admin',
            })->assertOk()->getContent();
            $this->assertStringContainsString('href="'.route('privacy').'"', $html, $role->value);
            $this->assertStringContainsString('href="'.route('terms').'"', $html, $role->value);
            $this->assertStringContainsString('Built with AI tools (Claude Code)', $html, $role->value);
        }
    }

    public function test_the_four_forms_carry_the_agreement_line(): void
    {
        foreach (['/contact', '/apply', '/login'] as $uri) {
            $this->get($uri)->assertOk()->assertSee('data-agree-terms', false)
                ->assertSee('By continuing you agree to the', false);
        }
        $this->assertStringContainsString("@include('partials.agree-terms')", file_get_contents(resource_path('views/sandbox/show.blade.php')));
    }

    public function test_what_we_store_about_you_lists_the_session_details_and_links_to_the_policy(): void
    {
        $text = $this->actingAs($this->signIn(Role::Employee))->get('/account/data')->assertOk()->getContent();
        $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES));

        $this->assertStringContainsString('IP address', $text);
        $this->assertStringContainsString('browser string', $text);
        foreach (self::KEYS as $key) {
            $this->assertStringContainsString($key, $text);
        }
        $this->actingAs($this->signIn(Role::Employee))->get('/account/data')->assertSee('href="'.route('privacy').'"', false);
    }

    public function test_the_landing_page_says_low_risk_payments_clear_automatically(): void
    {
        $this->assertStringContainsString('Low-risk payments are cleared automatically.', $this->text('/'));
    }

    public function test_a_sandbox_can_open_both_pages(): void
    {
        $this->setUpSandboxes();
        $this->startSandbox();

        $this->get('/privacy')->assertOk();
        $this->get('/terms')->assertOk();
    }
}
