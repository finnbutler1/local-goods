<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Loading skeletons (Batch B part 3): one shared component, used only where
 * something really loads after the page (the embedded Stripe Checkout).
 */
class SkeletonComponentTest extends TestCase
{
    private function css(): string
    {
        return file_get_contents(base_path('resources/css/app.css'));
    }

    public function test_the_skeleton_is_hidden_from_screen_readers_and_reserves_its_height(): void
    {
        $html = Blade::render('<x-skeleton lines="4" class="[--skeleton-h:22rem]" />');

        $this->assertStringContainsString('aria-hidden="true"', $html);
        $this->assertStringContainsString('data-skeleton', $html);
        $this->assertSame(4, substr_count($html, 'skeleton-line'));
        $this->assertStringContainsString('[--skeleton-h:22rem]', $html);
        $this->assertStringNotContainsString('role=', $html);
    }

    public function test_the_checkout_area_uses_the_skeleton_and_has_a_way_out(): void
    {
        $view = file_get_contents(resource_path('views/employer/partials/buy-card.blade.php'));

        $this->assertMatchesRegularExpression('/data-embedded-checkout[^>]*data-timeout-ms="15000"/s', $view);
        $this->assertStringContainsString('<x-skeleton', $view);
        $this->assertStringContainsString('data-checkout-reload', $view);
        // No loading line left that nothing would replace without JavaScript.
        $this->assertStringNotContainsString('data-checkout-loading', $view);
    }

    public function test_the_skeleton_shimmers_only_when_motion_is_allowed_and_is_gone_in_print(): void
    {
        $css = $this->css();
        $before = substr($css, 0, strpos($css, '@media (prefers-reduced-motion: no-preference)', strpos($css, '.skeleton-line')));

        // The animation is declared only inside the no-preference block.
        $this->assertStringNotContainsString('skeleton-sweep 1.6s', $before);
        $this->assertMatchesRegularExpression('/@media \(prefers-reduced-motion: no-preference\)\s*\{\s*\.skeleton-line\s*\{[^}]*animation: skeleton-sweep/s', $css);
        $this->assertStringContainsString('.js .skeleton', $css);
        $print = substr($css, strpos($css, '@media print'));
        $this->assertStringContainsString('.skeleton', $print);
    }

    public function test_the_loading_script_never_starts_a_new_load_when_it_gives_up(): void
    {
        $script = file_get_contents(resource_path('js/skeleton.js'));
        $checkout = file_get_contents(resource_path('js/checkout.js'));

        $this->assertStringContainsString('LOADING_TIMEOUT_MS = 15000', $script);
        // On the timeout, checkout.js aborts the request and never submits a form.
        $timeout = substr($checkout, strpos($checkout, 'onTimeout'), 400);
        $this->assertStringContainsString('abort.abort()', $timeout);
        $this->assertStringNotContainsString('requestSubmit', $timeout);
        $this->assertStringNotContainsString('.submit(', $timeout);
        $this->assertStringContainsString('if (gaveUp) return;', $checkout);
    }
}
