<?php

namespace Tests\Feature;

use App\Enums\Role;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Tests\Concerns\DuringJudging;
use Tests\TestCase;

/**
 * Cmd+P (print stylesheet): the built CSS has a print block, every layout
 * opens with a print-only header that says what the paper is (demo, fictional,
 * test or simulated money), and nothing that carries that honesty is hidden
 * in print.
 */
class PrintStylesheetTest extends TestCase
{
    use DuringJudging, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function printBlock(): string
    {
        $css = File::get(resource_path('css/app.css'));
        $start = strpos($css, '@media print');
        $this->assertNotFalse($start, 'resources/css/app.css has no @media print block.');

        return substr($css, $start);
    }

    public function test_the_built_css_has_a_print_block(): void
    {
        $manifest = json_decode(File::get(public_path('build/manifest.json')), true);
        $built = File::get(public_path('build/'.$manifest['resources/css/app.css']['file']));
        $this->assertStringContainsString('@media print', $built, 'Run npm run build: the built CSS has no print rules.');
        $this->assertStringContainsString('@page', $built);
    }

    public function test_the_print_block_hides_navigation_controls_and_widgets_and_keeps_tables_whole(): void
    {
        $print = $this->printBlock();
        foreach (['body > aside', 'header.sticky', '[data-sandbox-bar]', '[data-toasts]', '[data-sale-alert]', '[data-feedback-widget]', '.print-hide', '[data-district-map]', 'button,', 'display: table-header-group', 'break-inside: avoid', '--color-ink: #000', '--color-page: #fff'] as $needle) {
            $this->assertStringContainsString($needle, $print, "The print block should mention {$needle}.");
        }
    }

    public function test_every_layout_opens_with_the_print_header(): void
    {
        $pages = [
            'public layout' => $this->get('/privacy'),
            'sign-in layout' => $this->get('/login'),
            'signed-in layout' => $this->actingAs($this->signIn(Role::Employee))->get('/employee'),
        ];
        foreach ($pages as $name => $response) {
            $html = $response->assertOk()->getContent();
            $this->assertStringContainsString('data-print-header', $html, $name);
            $this->assertMatchesRegularExpression('/Printed [A-Z][a-z]+ \d{1,2}, \d{4}/', $html, $name);
            $this->assertStringContainsString('Local Goods · uselocalgoods.com', $html, $name);
            $this->assertStringContainsString('Demo: fictional data', $html, $name);
            $this->assertStringContainsString('Simulated payments, no real money', $html, $name);
        }
    }

    public function test_the_print_header_says_test_mode_when_stripe_runs_in_test_mode(): void
    {
        config(['services.stripe.key' => 'pk_test_not-a-real-key', 'services.stripe.secret' => 'sk_test_not-a-real-key', 'services.stripe.webhook_secret' => 'whsec_not-a-real-key']);
        $html = Blade::render('<x-print-header />');
        $this->assertStringContainsString('Stripe test mode, no real money', $html);
        $this->assertStringNotContainsString('Simulated', $html);
    }

    public function test_the_header_is_dated_in_washington_time(): void
    {
        $this->travelTo(Carbon::parse('2027-03-05 02:30:00', 'UTC')); // 9:30 pm on March 4 in DC
        $this->assertStringContainsString('Printed March 4, 2027', Blade::render('<x-print-header />'));
    }

    public function test_the_honesty_lines_are_never_hidden_in_print(): void
    {
        $this->assertStringNotContainsString('print-hide', File::get(resource_path('views/components/print-header.blade.php')));
        foreach (['layouts/app', 'components/guest-shell', 'components/app-shell'] as $layout) {
            $source = File::get(resource_path("views/{$layout}.blade.php"));
            $this->assertMatchesRegularExpression('/<x-print-header (:notice="\$printNotice" )?\/>/', $source, $layout);
            foreach (preg_split('/\R/', $source) as $line) {
                if (str_contains($line, 'fictional')) {
                    $this->assertStringNotContainsString('print-hide', $line, "{$layout}: the footer's honesty line must print.");
                }
            }
        }
        $css = $this->printBlock();
        // The one exception (Finn, 2026-12-29): a demo's impact report prints its own single notice instead.
        $exception = 'body:has(.report[data-one-notice]) :is([data-sandbox-bar], footer) { display: none !important; }';
        $this->assertSame(1, substr_count($css, $exception));
        $css = str_replace($exception, '', $css);
        $report = File::get(resource_path('views/reports/show.blade.php'));
        $this->assertStringContainsString(':print-notice="! $demo"', $report);
        $this->assertMatchesRegularExpression('/<p class="(?![^"]*print-hide)[^"]*" data-report-honesty>/', $report);
        foreach (File::allFiles(resource_path('views')) as $view) {
            if (preg_match('/:print-notice|data-one-notice/', $view->getContents()) === 1) {
                $this->assertSame('reports/show.blade.php', $view->getRelativePathname());
            }
        }
        $this->assertDoesNotMatchRegularExpression('/footer\s*\{[^}]*display:\s*none/', $css);
        $this->assertDoesNotMatchRegularExpression('/\[data-sandbox-bar\]\s*(,|\{)/', $css, 'The whole sandbox bar must not be hidden: its Sandbox note prints.');
        $this->assertStringContainsString('[data-sandbox-bar] :is(form, nav)', $css);
    }

    public function test_every_button_is_left_off_the_paper(): void
    {
        $this->assertStringContainsString('print-hide', Blade::render('<x-button>Approve</x-button>'));
        $this->assertStringContainsString('print-hide', Blade::render('<x-button href="/x">Go</x-button>'));
    }

    public function test_a_list_the_server_capped_says_how_many_it_shows(): void
    {
        $html = Blade::render('<x-show-more target="t" :limit="3" :loaded="50" noun="rows" :total="72" reload="/x?all=1" />');
        $this->assertStringContainsString('print-only', $html);
        $this->assertStringContainsString('Showing 50 of 72 rows. Open the page to see all.', $html);
        $this->assertStringNotContainsString('Showing', Blade::render('<x-show-more target="t" :limit="3" :loaded="8" noun="rows" />'));
    }
}
