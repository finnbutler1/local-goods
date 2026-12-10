<?php

namespace Tests\Feature;

use App\Enums\Role;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DuringJudging;
use Tests\TestCase;

/**
 * The header's theme control (ADR 0025, three choices since 2026-12): a button
 * that opens a native radio group, Light, Dark or Match my device. The server never picks a theme, so
 * without JavaScript the page follows the system setting through CSS.
 */
class ThemeToggleTest extends TestCase
{
    use DuringJudging, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_every_layout_has_the_theme_control_and_never_sets_a_theme_itself(): void
    {
        $pages = ['public' => $this->get('/'), 'sign-in' => $this->get(route('login')), 'eval' => $this->get(route('eval'))];
        foreach (Role::cases() as $role) {
            $this->signIn($role);
            $pages[$role->value] = $this->get(route($role->dashboardRoute()));
        }

        foreach ($pages as $name => $response) {
            $html = $response->assertOk()->getContent();
            $this->assertMatchesRegularExpression('#<button type="button" id="theme-menu-button" data-theme-menu-button aria-expanded="false" aria-controls="theme-menu-panel" aria-label="Theme: Match my device"#', $html, $name);
            $this->assertStringContainsString('id="theme-menu-panel"', $html, $name);
            $this->assertMatchesRegularExpression('#<legend class="sr-only">Theme</legend>#', $html, $name);
            foreach (['light' => 'Light', 'dark' => 'Dark', 'system' => 'Match my device'] as $value => $label) {
                $this->assertMatchesRegularExpression('#<input type="radio" name="theme-choice" value="'.$value.'"[^>]*>'.$label.'</label>#', $html, "{$name}: {$label}");
            }
            $this->assertSame(1, substr_count($html, 'data-theme-menu-button'), "{$name}: one control only");
            $this->assertMatchesRegularExpression('#data-theme-status role="status" aria-live="polite"#', $html, $name);
            $this->assertDoesNotMatchRegularExpression('#<html[^>]*data-theme#', $html, "{$name}: the server must not choose a theme");
        }
    }

    public function test_the_saved_choice_is_read_safely_before_the_page_paints(): void
    {
        $head = explode('</head>', $this->get('/')->getContent())[0];

        $this->assertStringContainsString("localStorage.getItem('lg-theme')", $head);
        $this->assertMatchesRegularExpression("#try \\{.*localStorage.*\\} catch \\(e\\) \\{ savedTheme = 'system'; \\}#s", $head, 'Blocked storage must not break the page: it means system.');
        $this->assertStringContainsString("savedTheme === 'light' || savedTheme === 'dark'", $head, 'Old saved light and dark keep working.');
        $this->assertStringContainsString('dataset.themeChoice = savedTheme', $head);
    }

    public function test_dark_mode_follows_the_system_setting_without_javascript(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));
        $this->assertStringContainsString("@media (prefers-color-scheme: dark) {\n    :root:not([data-theme='light']) {", $css);

        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true);
        $built = file_get_contents(public_path('build/'.$manifest['resources/css/app.css']['file']));
        $this->assertStringContainsString('prefers-color-scheme:dark', $built, 'Run npm run build: the built CSS has no dark mode.');
    }

    public function test_the_theme_script_saves_the_choice_inside_try_catch_and_listens_to_the_device(): void
    {
        $core = file_get_contents(resource_path('js/theme-core.js'));
        $js = file_get_contents(resource_path('js/theme.js'));

        $this->assertMatchesRegularExpression("#try \{\s*storage.setItem\(KEY, choice\);\s*\} catch#", $core);
        $this->assertStringContainsString("export const KEY = 'lg-theme';", $core);
        $this->assertStringContainsString("media.addEventListener('change'", $core);
        $this->assertStringContainsString("window.matchMedia('(prefers-color-scheme: dark)')", $js);
        $this->assertStringContainsString("`Theme: \${LABELS[", $js);
        $this->assertStringContainsString("import './theme.js';", file_get_contents(resource_path('js/app.js')));
    }
}
