<?php

namespace Tests\Feature;

use App\Enums\Role;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DuringJudging;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/**
 * Hover and press effects only on things you can click (Batch B part 3).
 * Every .card-link holds exactly one control, a real link stretched over it
 * (the audit rule in AccessibilityAudit); static cards never get the class.
 */
class ClickableCardsTest extends TestCase
{
    use DuringJudging, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function page(Role $role, string $route): string
    {
        return $this->actingAs($this->signIn($role))->get($route)->assertOk()->getContent();
    }

    public function test_admin_home_cards_are_cards_with_one_stretched_link(): void
    {
        foreach ([[Role::PlatformAdmin, '/admin', 5], [Role::BidAdmin, route('bid-admin.home'), 2]] as [$role, $url, $min]) {
            $html = $this->page($role, $url);
            $this->assertGreaterThanOrEqual($min, preg_match_all('/class="rule-top card-link[^"]*" data-home-card="/', $html));
            $this->assertSame([], AccessibilityAudit::problems($html));
        }
        // The public-judge-link card has a copy button: it must stay a plain card.
        $html = $this->page(Role::PlatformAdmin, '/admin');
        $this->assertDoesNotMatchRegularExpression('/card-link[^>]*data-home-card="public-judge-link"/', $html);
    }

    public function test_the_applications_queue_rows_hold_a_real_link(): void
    {
        $html = $this->page(Role::BidAdmin, route('bid-admin.applications'));

        preg_match_all('/<tr class="card-link" data-application-row.*?<\/tr>/s', $html, $rows);
        $this->assertNotEmpty($rows[0], 'the demo has sample applications');
        foreach ($rows[0] as $row) {
            $this->assertMatchesRegularExpression('/<a href="[^"]+application[^"]*" class="stretched-link /', $row);
        }
        $this->assertSame([], AccessibilityAudit::problems($html));
    }

    public function test_static_cards_and_rows_never_get_the_hover_class(): void
    {
        foreach ([
            [Role::PlatformAdmin, route('admin.contact.index')],
            [Role::PlatformAdmin, route('admin.feedback.index')],
            [Role::PlatformAdmin, route('admin.accounts')],
            [Role::BidAdmin, route('bid-admin.dashboard')],
            [Role::EmployerAdmin, route('employer.dashboard')],
            [Role::Merchant, route('merchant.dashboard')],
        ] as [$role, $url]) {
            $html = $this->page($role, $url);
            $this->assertStringNotContainsString('card-link', $html, $url);
            $this->assertStringNotContainsString('stretched-link', $html, $url);
        }
        $this->assertStringNotContainsString('card-link', $this->get('/')->getContent());
    }

    public function test_the_audit_refuses_a_card_with_a_second_control(): void
    {
        $bad = '<html lang="en"><head><title>x</title></head><body><main><h1>x</h1>'
            .'<div class="card-link"><a class="stretched-link" href="/a">One</a><button type="button">Two</button></div>'
            .'<div class="card-link"><a class="stretched-link" href="/a">One</a><form method="post"><input type="hidden" name="a"></form></div>'
            .'<a class="stretched-link" href="/b">Loose</a></main></body></html>';

        $problems = implode("\n", AccessibilityAudit::problems($bad));
        $this->assertSame(2, substr_count($problems, '.card-link must hold exactly one control'));
        $this->assertStringContainsString('outside a .card-link', $problems);
    }

    public function test_the_hover_styles_are_pointer_only_with_a_press_state_and_none_in_print(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertMatchesRegularExpression('/@media \(hover: hover\)\s*\{\s*\.card-link:hover\s*\{[^}]*background-color/s', $css);
        // The only unconditional rules are focus and press; hover is never outside the media query.
        $outside = preg_replace('/@media \(hover: hover\)\s*\{.*?\n\}\n/s', '', substr($css, 0, strpos($css, '@media print')));
        $this->assertDoesNotMatchRegularExpression('/\.card-link[^{,]*:hover\s*\{/', $outside);
        $this->assertStringContainsString('.card-link:active', $css);
        $this->assertStringContainsString('.card-link:has(.stretched-link:focus-visible)', $css);
        $this->assertStringContainsString('.stretched-link::after', substr($css, strpos($css, '@media print')));
        // Colours only: nothing moves, so there is nothing to turn off for reduced motion.
        $block = substr($css, strpos($css, '.card-link {'), 400);
        $this->assertStringNotContainsString('transform', $block);
    }
}
