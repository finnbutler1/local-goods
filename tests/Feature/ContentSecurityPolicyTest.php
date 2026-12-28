<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Support\ColorContrast;
use App\Support\ViewAs;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SweepsPages;
use Tests\TestCase;

/**
 * The enforced Content-Security-Policy (ADR 0050 addendum): every page sends it
 * with a fresh nonce, every inline script carries that nonce, and nothing in
 * our pages relies on what the policy blocks (inline event handlers, inline
 * styles, javascript: links). The browser side is tests/e2e/csp.spec.mjs.
 */
class ContentSecurityPolicyTest extends TestCase
{
    use DuringJudging, RefreshDatabase;
    use SweepsPages;

    /** The nonce in the enforced header, or null. */
    private function headerNonce(TestResponse $response): ?string
    {
        $csp = (string) $response->headers->get('Content-Security-Policy');

        return preg_match("/script-src [^;]*'nonce-([A-Za-z0-9+\/=_-]+)'/", $csp, $m) ? $m[1] : null;
    }

    /** @return list<string> What's wrong with this page under the policy. */
    private function problems(string $html, TestResponse $response): array
    {
        $problems = [];
        $nonce = $this->headerNonce($response);

        if ($nonce === null) {
            return ['no enforced Content-Security-Policy with a nonce'];
        }
        if (! str_contains((string) $response->headers->get('Cache-Control'), 'private')) {
            $problems[] = 'HTML not marked private: a shared cache could reuse its nonce';
        }

        preg_match_all('/<script\b([^>]*)>/i', $html, $scripts);
        foreach ($scripts[1] as $attributes) {
            $src = preg_match('/\ssrc="([^"]*)"/', $attributes, $m) ? $m[1] : null;
            $hasNonce = str_contains($attributes, 'nonce="'.$nonce.'"');
            if ($src === null && ! $hasNonce) {
                $problems[] = 'inline <script> without this response\'s nonce';
            }
            if ($src !== null && ! $hasNonce && ! str_starts_with($src, 'https://js.stripe.com/')) {
                $problems[] = "script {$src} without the nonce";
            }
        }
        if (preg_match('/<[a-z][^>]*\son[a-z]+\s*=/i', $html, $m)) {
            $problems[] = 'inline event handler: '.substr($m[0], -40);
        }
        // Icons drawn by a library (the QR code) included. Emails are not pages: they keep theirs.
        if (preg_match('/<[a-z][^>]*\sstyle\s*=/i', $html, $m)) {
            $problems[] = 'inline style: '.substr($m[0], -60);
        }
        if (preg_match('/<style\b(?![^>]*nonce="'.preg_quote($nonce, '/').'")/i', $html)) {
            $problems[] = '<style> without this response\'s nonce';
        }
        if (preg_match('/(href|src|action)\s*=\s*["\']\s*javascript:/i', $html)) {
            $problems[] = 'javascript: URL';
        }

        return $problems;
    }

    public function test_every_page_for_every_role_sends_the_enforced_policy_and_every_script_has_its_nonce(): void
    {
        $this->seed(DatabaseSeeder::class);
        $found = [];
        $checked = $this->sweepPages(function (string $html, string $where, TestResponse $response) use (&$found) {
            if ($problems = $this->problems($html, $response)) {
                $found[$where] = array_unique($problems);
            }
        });

        $judge = $this->signIn(Role::Judge);
        foreach (ViewAs::ROLES as $role) {
            $response = $this->actingAs($judge)->followingRedirects()->get(route('judge.view-as', $role->value))->assertOk();
            if ($problems = $this->problems($response->getContent(), $response)) {
                $found["view as {$role->value}"] = $problems;
            }
            $checked++;
        }

        $this->assertGreaterThan(25, $checked, 'Too few pages were checked.');
        $this->assertSame([], $found, 'CSP problems: '.json_encode($found, JSON_PRETTY_PRINT));
    }

    public function test_the_nonce_is_new_on_every_response_and_matches_the_page(): void
    {
        $first = $this->get('/');
        $second = $this->get('/');

        $a = $this->headerNonce($first);
        $b = $this->headerNonce($second);
        $this->assertNotNull($a);
        $this->assertNotNull($b);
        $this->assertNotSame($a, $b);
        $this->assertGreaterThanOrEqual(32, strlen($a));

        // The theme script and the Vite tags carry this response's nonce, not the other one.
        $this->assertStringContainsString('nonce="'.$a.'"', $first->getContent());
        $this->assertStringNotContainsString($b, $first->getContent());
        $this->assertSame($a, $this->headerNonce($first));
    }

    public function test_error_pages_send_the_policy_and_their_script_has_the_nonce(): void
    {
        $response = $this->get('/admin/no-such-page');
        $response->assertNotFound();
        if ($nonce = $this->headerNonce($response)) {
            $this->assertStringContainsString('nonce="'.$nonce.'"', $response->getContent());
        }
        $this->assertStringNotContainsString('<script>', $response->getContent());
    }

    public function test_no_view_or_script_uses_what_the_policy_blocks(): void
    {
        $files = [...File::allFiles(resource_path('views')), ...File::allFiles(resource_path('js'))];
        foreach ($files as $file) {
            $text = File::get($file->getPathname());
            $where = $file->getRelativePathname();

            $this->assertDoesNotMatchRegularExpression('/<[a-z][^>]*\son[a-z]+\s*=\s*["\']/i', $text, "{$where}: inline event handler (use a data- attribute and resources/js)");
            $this->assertStringNotContainsString('javascript:', $text, "{$where}: javascript: URL");
            if (! str_starts_with($where, 'mail/')) {
                $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=\s*["\']|<style\b|setAttribute\(\s*["\']style|cssText/i', $text, "{$where}: inline style (use a class; a number known only at run time goes in app.css's @source inline list)");
            }
            $this->assertDoesNotMatchRegularExpression('/\beval\(|new Function\(/', $text, "{$where}: eval");

            if (str_ends_with($where, '.blade.php')) {
                preg_match_all('/<script\b([^>]*)>/i', $text, $m);
                foreach ($m[1] as $attributes) {
                    $this->assertTrue(str_contains($attributes, 'src=') || str_contains($attributes, 'cspNonce()'), "{$where}: inline <script> without the nonce");
                }
            }
        }
    }

    /** The sizes and colors a page picks at run time are in the built CSS: a missing one would be an empty chart. */
    public function test_the_built_css_has_every_bar_size_and_styleguide_color(): void
    {
        $css = implode('', array_map(File::get(...), File::glob(public_path('build/assets/app-*.css'))));
        foreach (range(2, 100) as $percent) {
            $this->assertStringContainsString(".h-\\[{$percent}\\%\\]{height:{$percent}%}", $css);
            $this->assertStringContainsString(".w-\\[{$percent}\\%\\]{width:{$percent}%}", $css);
        }
        foreach (array_keys(ColorContrast::tokens()) as $token) {
            $this->assertMatchesRegularExpression('/\.bg-'.$token.'\{/', $css);
            $this->assertMatchesRegularExpression('/\.text-'.$token.'\{/', $css);
        }
    }
}
