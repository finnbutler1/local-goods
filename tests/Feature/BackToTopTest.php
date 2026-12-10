<?php

namespace Tests\Feature;

use App\Enums\Role;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** One shared Back to top link in every layout (public, sign-in, signed-in). */
class BackToTopTest extends TestCase
{
    use RefreshDatabase;

    private function assertOneBackToTop(string $html, string $where): void
    {
        $this->assertSame(1, substr_count($html, 'data-back-to-top'), $where);
        $this->assertMatchesRegularExpression('/<a href="#main" data-back-to-top hidden class="[^"]*print-hide[^"]*">/', $html, $where);
        $this->assertStringContainsString('Back to top', $html, $where);
    }

    public function test_public_sign_in_and_signed_in_layouts_each_have_one_hidden_by_default(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertOneBackToTop($this->get('/')->assertOk()->getContent(), 'public');
        $this->assertOneBackToTop($this->get(route('login'))->assertOk()->getContent(), 'sign-in');

        $this->signIn(Role::Employee);
        $this->assertOneBackToTop($this->get(route('employee.wallet'))->assertOk()->getContent(), 'signed in');
    }

    public function test_it_is_left_off_the_printed_page_and_waits_for_the_script(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));
        $print = substr($css, strpos($css, '@media print'));

        $this->assertStringContainsString('[data-back-to-top]', $print);
        $this->assertStringContainsString('.back-to-top[inert]', $css);
        $this->assertStringContainsString('prefers-reduced-motion: no-preference', $css);
        $this->assertStringContainsString("getElementById('main')?.focus", file_get_contents(resource_path('js/back-to-top.js')));
    }
}
