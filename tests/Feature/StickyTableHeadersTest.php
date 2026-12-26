<?php

namespace Tests\Feature;

use App\Enums\Role;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DuringJudging;
use Tests\TestCase;

/**
 * Sticky table headers on long tables (Batch B part 3): opt-in with
 * <x-rtable sticky>, from 40rem up only, below the top bar, never in print.
 */
class StickyTableHeadersTest extends TestCase
{
    use DuringJudging, RefreshDatabase;

    /** Views and the label of each long table that must be sticky. */
    private const LONG_TABLES = [
        'dashboards/merchant.blade.php' => ['Redemptions received', 'Payout history'],
        'dashboards/employer.blade.php' => ['Purchases and returned credit'],
        'admin/payment-limits.blade.php' => ['Payment limit changes table'],
        'admin/accounts.blade.php' => ['Accounts table'],
        'bid-admin/applications/index.blade.php' => ['Applications table'],
        'bid-admin/fees.blade.php' => ['Fee changes table'],
        'bid-admin/partnership.blade.php' => ['Partnership change table', 'Partnership changes table'],
        'bid-admin/program-fee.blade.php' => ['District detail changes'],
        'money/where.blade.php' => ['Sweeps to Local Goods Operating'],
        'admin/reconciliation.blade.php' => ['Demo merchants and their Stripe status'],
        'bid-admin/corrections.blade.php' => ['Decided corrections'],
        'bid-admin/demo-activity.blade.php' => ['Latest demo activity actions'],
        'bid-admin/participation.blade.php' => ['Participating merchants table'],
        'admin/adjudication.blade.php' => ['{{ $title }} table'],
        'admin/partials/adjudication-participants.blade.php' => ['{{ $title }} table'],
        'partials/adjudication-group.blade.php' => ['{{ $label }}: disputed cases'],
        'partials/fraud-eval-results.blade.php' => ['Agreement for every eval run table'],
        'eval-merchants.blade.php' => ['Every merchant eval run table'],
    ];

    private function css(): string
    {
        return file_get_contents(resource_path('css/app.css'));
    }

    public function test_every_listed_long_table_is_sticky_and_has_column_headers(): void
    {
        foreach (self::LONG_TABLES as $file => $labels) {
            $view = file_get_contents(resource_path('views/'.$file));
            foreach ($labels as $label) {
                $this->assertMatchesRegularExpression('/<x-rtable sticky[^\n]*'.preg_quote($label, '/').'/', $view, "$file: $label");
            }
            // Every header cell in a sticky table's head names a column: <th scope="col">.
            preg_match_all('/<thead.*?<\/thead>/s', $view, $heads);
            foreach ($heads[0] as $head) {
                preg_match_all('/<th\b[^>]*>/', $head, $ths);
                foreach ($ths[0] as $th) {
                    $this->assertStringContainsString('scope="col"', $th, "$file: $th");
                }
            }
        }
    }

    public function test_short_tables_are_left_alone(): void
    {
        foreach (['districts/who-does-what.blade.php', 'legal/privacy.blade.php', 'projections/business-model.blade.php', 'bid-admin/applications/show.blade.php'] as $file) {
            $this->assertStringNotContainsString('<x-rtable sticky', file_get_contents(resource_path('views/'.$file)), $file);
        }
    }

    public function test_pages_render_the_marker_and_the_scroll_box_stays_focusable(): void
    {
        $this->seed(DatabaseSeeder::class);

        $html = $this->actingAs($this->signIn(Role::BidAdmin))->get(route('bid-admin.applications'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<div[^>]*rtable-wrap[^>]*role="region" tabindex="0" aria-label="Applications table"\s+data-sticky/', $html);

        $html = $this->actingAs($this->signIn(Role::PlatformAdmin))->get(route('admin.accounts'))->assertOk()->getContent();
        $this->assertStringContainsString('data-sticky', $html);
    }

    public function test_the_stylesheet_sticks_below_the_top_bar_on_wide_screens_only_and_never_in_print(): void
    {
        $css = $this->css();

        $this->assertStringContainsString('--app-header-h: 4.125rem', $css);
        $this->assertStringContainsString('scroll-padding-top: calc(var(--app-header-h)', $css);
        $this->assertMatchesRegularExpression('/@media \(width >= 40rem\)\s*\{\s*\.rtable-wrap\[data-sticky\]\s*\{\s*--sticky-top: var\(--app-header-h\)/s', $css);
        $this->assertMatchesRegularExpression('/\.rtable-wrap\[data-sticky\] > table > thead > tr > th\s*\{[^}]*position: sticky;[^}]*top: var\(--sticky-top[^}]*background-color: var\(--color-page\)/s', $css);

        // Nothing sticky inside the phone block (the cards carry their own labels).
        preg_match_all('/@media \(width < 40rem\)\s*\{(?:[^{}]|\{[^{}]*\})*\}/s', $css, $phone);
        foreach ($phone[0] as $block) {
            $this->assertStringNotContainsString('position: sticky', $block);
        }
        // Sideways scrolling is kept for tables that really are wider than their box.
        $this->assertMatchesRegularExpression('/\[data-sticky\]\[data-overflows\]\s*\{[^}]*overflow: auto;[^}]*max-height/s', $css);

        $print = substr($css, strpos($css, '@media print'));
        $this->assertMatchesRegularExpression('/\.rtable-wrap\[data-sticky\] > table > thead > tr > th\s*\{\s*position: static !important/', $print);
        $this->assertStringContainsString('display: table-header-group', $print);
    }

    public function test_the_header_is_as_tall_as_the_variable_says(): void
    {
        $shell = file_get_contents(resource_path('views/components/app-shell.blade.php'));

        // 4rem (min-h-16) plus the 2px rule (border-b-2) = 4.125rem.
        $this->assertStringContainsString('<header class="sticky top-0 z-20 border-b-2 border-frame bg-page">', $shell);
        $this->assertStringContainsString('min-h-16', $shell);
    }
}
