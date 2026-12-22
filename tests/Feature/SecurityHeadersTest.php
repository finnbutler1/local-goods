<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DuringJudging;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use DuringJudging, RefreshDatabase;

    private function assertBaseline(TestResponse $r): void
    {
        $r->assertHeader('X-Content-Type-Options', 'nosniff');
        $r->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $r->assertHeader('X-Frame-Options', 'DENY');
        $this->assertStringContainsString('camera=()', $r->headers->get('Permissions-Policy'));
        $this->assertStringContainsString('microphone=()', $r->headers->get('Permissions-Policy'));
        $this->assertStringContainsString('geolocation=()', $r->headers->get('Permissions-Policy'));
        $this->assertStringNotContainsString('payment', $r->headers->get('Permissions-Policy'));
        // Enforced (ADR 0050 addendum), plus a stricter report-only copy with no inline styles.
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-[^']+'/", (string) $r->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString("'unsafe-inline'", (string) $r->headers->get('Content-Security-Policy-Report-Only'));
    }

    public function test_public_pages_have_the_headers(): void
    {
        $this->assertBaseline($this->get('/'));
        $this->assertBaseline($this->get('/login'));
    }

    public function test_signed_in_pages_have_the_headers(): void
    {
        $judge = User::factory()->role(Role::Judge)->create();
        $this->assertBaseline($this->actingAs($judge)->get('/judge'));
    }

    public function test_csp_is_enforced_runs_no_injected_script_and_allows_stripe(): void
    {
        $csp = $this->get('/')->headers->get('Content-Security-Policy');

        $this->assertMatchesRegularExpression("/script-src (?![^;]*'unsafe-inline')(?![^;]*'unsafe-eval')/", $csp);
        foreach (['https://js.stripe.com', 'https://*.js.stripe.com', 'https://api.stripe.com', 'https://hooks.stripe.com', 'https://checkout.stripe.com'] as $origin) {
            $this->assertStringContainsString($origin, $csp);
        }
        foreach (["frame-ancestors 'none'", "object-src 'none'", "base-uri 'self'", "default-src 'self'"] as $rule) {
            $this->assertStringContainsString($rule, $csp);
        }
        // Inline styles stay allowed for now; the report-only copy lists what removing them would block.
        $this->assertStringContainsString("style-src 'self' 'unsafe-inline'", $csp);
    }

    public function test_upgrade_insecure_requests_only_over_https(): void
    {
        $this->assertStringNotContainsString('upgrade-insecure-requests', $this->get('/')->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('upgrade-insecure-requests', $this->get('https://localhost/')->headers->get('Content-Security-Policy'));
    }

    public function test_the_kill_switch_sends_the_same_policy_report_only(): void
    {
        config(['security.csp_enforce' => false]);
        $r = $this->get('/');

        $this->assertNull($r->headers->get('Content-Security-Policy'));
        $reportOnly = (string) $r->headers->get('Content-Security-Policy-Report-Only');
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-[^']+'/", $reportOnly);
        $this->assertStringContainsString("style-src 'self' 'unsafe-inline'", $reportOnly);
    }

    public function test_only_exactly_false_turns_enforcement_off(): void
    {
        $read = function (?string $value): bool {
            $value === null ? putenv('CSP_ENFORCE') : putenv("CSP_ENFORCE={$value}");
            $_ENV['CSP_ENFORCE'] = $_SERVER['CSP_ENFORCE'] = $value;
            if ($value === null) {
                unset($_ENV['CSP_ENFORCE'], $_SERVER['CSP_ENFORCE']);
            }

            return (require config_path('security.php'))['csp_enforce'];
        };

        try {
            $this->assertTrue($read(null));
            $this->assertTrue($read('true'));
            $this->assertTrue($read('0'));
            $this->assertTrue($read('no'));
            $this->assertFalse($read('false'));
        } finally {
            $read(null);
        }
    }

    public function test_no_deploy_file_or_seeder_sets_the_switch(): void
    {
        $files = collect([...File::allFiles(base_path('.ebextensions')), ...File::allFiles(base_path('.platform')), ...File::allFiles(base_path('scripts')), ...File::allFiles(database_path('seeders'))])
            ->merge(File::glob(base_path('.github/workflows/*')))->merge([base_path('.env.example'), base_path('phpunit.xml')]);
        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression('/CSP_ENFORCE\s*[:=]/', File::get((string) $file), (string) $file);
        }
    }

    public function test_hsts_only_on_https_and_without_preload(): void
    {
        $this->assertNull($this->get('/')->headers->get('Strict-Transport-Security'));

        $hsts = $this->get('https://localhost/')->headers->get('Strict-Transport-Security');
        $this->assertSame('max-age=31536000; includeSubDomains', $hsts);
        $this->assertStringNotContainsString('preload', $hsts);
    }

    public function test_health_check_and_webhook_get_none_of_them(): void
    {
        foreach ([$this->get('/up'), $this->postJson('/stripe/webhook', [])] as $r) {
            foreach (['X-Content-Type-Options', 'X-Frame-Options', 'Referrer-Policy', 'Permissions-Policy', 'Content-Security-Policy', 'Content-Security-Policy-Report-Only', 'Strict-Transport-Security'] as $h) {
                $this->assertNull($r->headers->get($h), "$h on a path that must stay untouched");
            }
        }
    }
}
