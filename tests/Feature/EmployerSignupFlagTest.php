<?php

namespace Tests\Feature;

use App\Enums\Role;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\MakesEmployerApplications;
use Tests\Concerns\SweepsPages;
use Tests\TestCase;

/**
 * EMPLOYER_SIGNUP_ENABLED (ADR 0047 step 8): off unless exactly true; off
 * = every /employers/apply route is 404 and no page links there; never set
 * in a deploy file or seeder.
 */
class EmployerSignupFlagTest extends TestCase
{
    use MakesEmployerApplications;
    use RefreshDatabase;
    use SweepsPages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_it_is_off_by_default_and_only_exactly_true_switches_it_on(): void
    {
        $defaults = require config_path('employer_signup.php');
        $this->assertFalse($defaults['enabled']);
        $this->assertStringContainsString("env('EMPLOYER_SIGNUP_ENABLED', false) === true", File::get(config_path('employer_signup.php')));
        $this->assertFalse(config('employer_signup.enabled'));
    }

    public function test_off_every_route_is_404(): void
    {
        $this->realDistrict();
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with((string) $r->getName(), 'employers.apply'));
        $this->assertCount(5, $routes);

        foreach ($routes as $route) {
            $method = in_array('POST', $route->methods(), true) ? 'post' : 'get';
            $this->{$method}('/'.$route->uri())->assertNotFound();
        }

        config(['employer_signup.enabled' => true]);
        $this->get(route('employers.apply'))->assertOk();
        $this->get(route('employers.apply.status'))->assertOk();
    }

    public function test_off_no_page_links_to_the_form(): void
    {
        $this->realDistrict();
        $checked = $this->sweepPages(function (string $body, string $where) {
            $this->assertStringNotContainsString('/employers/apply', $body, "{$where} links to the closed employer sign-up form");
        }, roles: [Role::PlatformAdmin, Role::BidAdmin, Role::EmployerAdmin]);
        $this->assertGreaterThan(20, $checked);
    }

    public function test_on_the_landing_page_and_faq_link_to_it(): void
    {
        config(['employer_signup.enabled' => true]);
        $this->get('/')->assertOk()->assertSee(route('employers.apply'), false);
        $this->get(route('faq'))->assertOk()->assertSee(route('employers.apply'), false);
    }

    public function test_no_deploy_file_or_seeder_switches_it_on(): void
    {
        $files = collect([...File::allFiles(base_path('.ebextensions')), ...File::allFiles(base_path('.platform')), ...File::allFiles(base_path('scripts')), ...File::allFiles(database_path('seeders'))])
            ->merge(File::glob(base_path('.github/workflows/*')))->merge([base_path('.env.example'), base_path('phpunit.xml')]);
        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression('/EMPLOYER_SIGNUP_ENABLED\s*[:=]\s*["\']?\w/', File::get((string) $file), (string) $file);
            $this->assertStringNotContainsString("employer_signup.enabled' => true", File::get((string) $file), (string) $file);
        }
    }
}
