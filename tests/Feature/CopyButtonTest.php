<?php

namespace Tests\Feature;

use App\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Symfony\Component\Finder\Finder;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/**
 * <x-copy-button>: a real button named "Copy <what>", a target that is on the
 * page, a polite "Copied." line, hidden without JavaScript. Never on a secret.
 */
class CopyButtonTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_component_renders_a_named_button_with_a_status_line(): void
    {
        $html = Blade::render('<p id="ref-1">LG-000001</p><x-copy-button target="ref-1" what="purchase reference" />');

        $this->assertStringContainsString('data-copy="#ref-1"', $html);
        $this->assertStringContainsString('data-copy-status="#ref-1-copy-status"', $html);
        $this->assertStringContainsString('type="button"', $html);
        $this->assertStringNotContainsString('aria-label', $html);
        $this->assertStringContainsString('<span class="sr-only">Copy purchase reference</span>', $html);
        $this->assertStringNotContainsString('title=', $html);
        $this->assertSame(2, substr_count($html, '<svg'));
        $this->assertSame(2, substr_count($html, 'aria-hidden="true" focusable="false"'), 'both icons are hidden from screen readers');
        $this->assertStringContainsString('<span class="copy-tip" aria-hidden="true" data-copy-tip>Copy</span>', $html);
        $this->assertMatchesRegularExpression('/id="ref-1-copy-status" role="status" aria-live="polite"/', $html);
        $this->assertStringContainsString('copy-wrap', $html, 'the class that hides it without JavaScript');
        $this->assertSame([], array_values(array_filter(AccessibilityAudit::problems('<html lang="en"><body>'.$html.'</body></html>'), fn ($p) => str_contains($p, 'copy'))));
    }

    public function test_the_audit_rejects_a_bad_copy_button(): void
    {
        $page = fn (string $body) => AccessibilityAudit::problems('<html lang="en"><body>'.$body.'</body></html>');
        $has = fn (array $problems, string $needle) => count(array_filter($problems, fn ($p) => str_contains($p, $needle))) > 0;

        $this->assertTrue($has($page('<button type="button" data-copy="#nope" data-copy-status="#s">Copy x</button><p id="s" role="status" aria-live="polite"></p>'), 'not on the page'));
        $this->assertTrue($has($page('<p id="t">x</p><button type="button" data-copy="#t" data-copy-status="#s" aria-label="Copy x">Copy x</button><p id="s" role="status" aria-live="polite"></p>'), 'visible text'));
        $this->assertTrue($has($page('<p id="t">x</p><button type="button" data-copy="#t">Copy x</button>'), 'no polite status'));
        $this->assertTrue($has($page('<p id="t">x</p><button type="button" data-copy="#t" data-copy-status="#s">Copy</button><p id="s" role="status" aria-live="polite"></p>'), 'visible text'));
        $this->assertTrue($has($page('<p id="t">x</p><button type="button" data-copy="#t" data-copy-status="#s"><svg aria-hidden="true"></svg><span aria-hidden="true">Copy</span></button><p id="s" role="status" aria-live="polite"></p>'), 'visible text'), 'an icon and tooltip alone are not a name');
        $this->assertFalse($has($page('<p id="t">x</p><button type="button" data-copy="#t" data-copy-status="#s"><svg aria-hidden="true"></svg><span class="sr-only">Copy x</span><span aria-hidden="true">Copy</span></button><p id="s" role="status" aria-live="polite"></p>'), 'copy button'));
        $this->assertTrue($has($page('<p data-recovery-codes id="t">x</p><button type="button" data-copy="#t" data-copy-status="#s">Copy x</button><p id="s" role="status" aria-live="polite"></p>'), 'never copy'));
    }

    public function test_the_reviewer_link_announces_copied(): void
    {
        $this->signIn(Role::PlatformAdmin);
        $this->post('/admin/reviewers', ['name' => 'Casey Morgan', 'email' => 'casey.copy@example.test', 'reviewer_type' => 'contest_judge'])
            ->assertRedirect('/admin/reviewers');

        $html = $this->get('/admin/reviewers')->assertOk()->getContent();

        $this->assertStringContainsString('data-copy="#reviewer-link"', $html);
        $this->assertStringContainsString('data-copy-status="#reviewer-link-copy-status"', $html);
        $this->assertMatchesRegularExpression('/id="reviewer-link-copy-status" role="status" aria-live="polite"/', $html);
        $this->assertStringContainsString('magic link', $html);
        $this->assertSame([], AccessibilityAudit::problems($html));
    }

    public function test_the_status_link_has_a_copy_button_and_a_privacy_note_beside_it(): void
    {
        $html = view('apply.sent', ['link' => 'https://example.test/apply/status#1.fake-token-not-a-real-one'])->render();

        $this->assertStringContainsString('data-copy="#status-link"', $html);
        $this->assertStringContainsString('Copy', $html);
        $this->assertMatchesRegularExpression('/data-status-link-note>Keep this link private\. Anyone who has it can see your application\./', $html);
        $this->assertSame([], array_values(array_filter(AccessibilityAudit::problems($html), fn ($p) => str_contains($p, 'copy'))));
    }

    public function test_recovery_codes_and_pay_codes_have_no_copy_button(): void
    {
        foreach (['account/two-step.blade.php', 'employee/partials/pay-code-card.blade.php', 'employee/partials/pay-in-person.blade.php', 'merchant', 'auth', 'account/show.blade.php'] as $path) {
            $full = resource_path('views/'.$path);
            $files = is_dir($full) ? iterator_to_array((new Finder)->files()->in($full)->name('*.php'), false) : [new \SplFileInfo($full)];
            foreach ($files as $file) {
                $source = file_get_contents($file->getPathname());
                $this->assertStringNotContainsString('x-copy-button', $source, $file->getPathname());
                $this->assertStringNotContainsString('data-copy', $source, $file->getPathname());
            }
        }
    }

    public function test_only_the_listed_views_use_a_copy_button(): void
    {
        $allowed = [
            'admin/reviewers.blade.php', 'dashboards/admin-home.blade.php', 'apply/sent.blade.php', 'dashboards/employer.blade.php', 'employer/partials/buy-card.blade.php',
            'employee/partials/payment-result.blade.php', 'bid-admin/corrections.blade.php', 'components/copy-button.blade.php',
            // Invite links (ADR 0047 step 6), shown once, like a reviewer's magic link: Finn asked for the copy button.
            'invitations/partials/new-link.blade.php',
            // The employer sign-up status link (ADR 0047 step 8), shown once, like apply/sent's.
            'employers/apply/sent.blade.php',
        ];
        $used = [];
        foreach ((new Finder)->files()->in(resource_path('views'))->name('*.php') as $file) {
            if (preg_match('/<x-copy-button|data-copy=/', $file->getContents())) {
                $used[] = str_replace('\\', '/', $file->getRelativePathname());
            }
        }
        sort($used);
        sort($allowed);
        $this->assertSame($allowed, $used, 'A new copy button needs a reason: say so in CopyButtonTest and never use it on a secret.');
    }

    public function test_the_icon_keeps_a_44px_tap_area_without_growing_the_line(): void
    {
        $css = file_get_contents(base_path('resources/css/app.css'));

        // The icon button is small; its tap area is a 44px (2.75rem) pseudo-element.
        $this->assertMatchesRegularExpression('/\.copy-button::after\s*\{[^}]*width:\s*2\.75rem;[^}]*height:\s*2\.75rem;/', $css);
        // Beside an input it is a real 44px box.
        $this->assertMatchesRegularExpression('/\.copy-wrap-field \.copy-button\s*\{[^}]*width:\s*2\.75rem;[^}]*height:\s*2\.75rem;/', $css);
        $this->assertMatchesRegularExpression('/\.js \.copy-wrap\s*\{[^}]*display:\s*inline-flex;/', $css, 'shown only once JavaScript runs');
        $this->assertMatchesRegularExpression('/\.copy-wrap\s*\{\s*display:\s*none;/', $css, 'hidden without JavaScript');
    }
}
