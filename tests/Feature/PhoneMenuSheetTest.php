<?php

namespace Tests\Feature;

use App\Enums\Role;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DuringJudging;
use Tests\TestCase;

/**
 * The phone menus (public Site menu, the tab bar's Menu and More) are dialog
 * sheets driven by one script, resources/js/modal-menu.js. The behaviour (focus
 * trap, inert page, scroll lock, live regions left alone) is checked in a real
 * browser by tests/e2e/mobile-menu.spec.mjs; here, the markup it relies on.
 */
class PhoneMenuSheetTest extends TestCase
{
    use DuringJudging, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function assertSheet(string $html, string $id, string $title, string $name): void
    {
        $this->assertMatchesRegularExpression('#<button type="button" id="'.$id.'-button" aria-expanded="false" aria-controls="'.$id.'" data-menu-button#', $html, $name);
        $this->assertMatchesRegularExpression('#<div id="'.$id.'" data-menu-panel data-sheet="(top|bottom)" role="dialog" aria-modal="true" aria-labelledby="'.$id.'-title"#', $html, $name);
        $this->assertMatchesRegularExpression('#<h2 id="'.$id.'-title"[^>]*>'.$title.'</h2>#', $html, $name);
        $this->assertMatchesRegularExpression('#data-menu-close[^>]*>Close<#', $html, "{$name}: a Close button");
        $this->assertMatchesRegularExpression('#<div data-menu\s+data-menu-modal#', $html, $name);
    }

    public function test_the_public_site_menu_is_a_named_dialog_sheet(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertSheet($html, 'site-menu', 'Site menu', 'public');
        $this->assertStringContainsString('data-sheet="top"', $html);
    }

    public function test_the_signed_in_tab_bar_menus_are_dialog_sheets(): void
    {
        foreach ([Role::BidAdmin, Role::PlatformAdmin] as $role) {
            $this->signIn($role);
            $html = $this->get(route($role->dashboardRoute()))->assertOk()->getContent();
            $this->assertSheet($html, 'tab-menu', 'Menu', $role->value);
            $this->assertStringContainsString('data-sheet="bottom"', $html, $role->value);
        }
    }

    public function test_desktop_dropdowns_stay_plain_disclosures(): void
    {
        $this->signIn(Role::BidAdmin);
        $html = $this->get(route(Role::BidAdmin->dashboardRoute()))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<div id="account-menu" data-menu-panel class=#', $html);
        $this->assertStringNotContainsString('id="account-menu" data-menu-panel data-sheet', $html);
    }

    public function test_the_script_leaves_live_regions_alone_and_never_adds_aria_hidden(): void
    {
        $js = file_get_contents(resource_path('js/modal-menu.js'));

        foreach (['[data-toasts]', '[data-toast-live]', '[role="status"]', '[role="alert"]', '[aria-live]'] as $live) {
            $this->assertStringContainsString($live, $js);
        }
        $this->assertStringContainsString('child.inert = true', $js);
        $this->assertSame(1, substr_count($js, 'aria-hidden'), 'Only the backdrop is aria-hidden; the page behind is inert.');
        $this->assertStringContainsString("import './modal-menu.js';", file_get_contents(resource_path('js/app.js')));
    }

    public function test_motion_only_when_allowed(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        foreach (['menu-slide-up', 'menu-slide-down', 'menu-fade'] as $animation) {
            $this->assertMatchesRegularExpression('#@media \(prefers-reduced-motion: no-preference\) \{[^@]*animation: '.$animation.'#', $css, $animation);
        }
    }
}
