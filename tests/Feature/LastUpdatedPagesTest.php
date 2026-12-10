<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Tests\Concerns\DuringJudging;
use Tests\TestCase;

/**
 * Every public policy / "how it works" page says when it last changed, in one
 * plain paragraph under its h1 (config('localgoods.pages_updated'); /privacy and
 * /terms use policies_updated). The Guide and FAQ pages get a row here when
 * they are built.
 */
class LastUpdatedPagesTest extends TestCase
{
    use DuringJudging, RefreshDatabase;

    /** path => config key; the business model page needs a signed-in role. */
    private const PAGES = [
        '/privacy' => 'privacy',
        '/terms' => 'terms',
        '/security' => 'security',
        '/coming-next' => 'coming-next',
        '/who-does-what' => 'who-does-what',
        '/district' => 'district',
        '/projection' => 'projection',
        '/eval' => 'eval',
        '/faq' => 'faq',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function assertDated(string $html, string $key): void
    {
        $this->assertSame(1, preg_match('/<p[^>]*data-last-updated[^>]*>\s*Last updated: <time datetime="(\d{4}-\d{2}-\d{2})">([^<]+)<\/time>\s*<\/p>/', $html, $m), "No valid Last updated paragraph for {$key}.");
        $date = Carbon::createFromFormat('Y-m-d', $m[1]);
        $this->assertSame($m[1], $date->format('Y-m-d'), 'Not a real date.');
        $this->assertFalse($date->isFuture(), "{$key} is dated in the future.");
        $this->assertSame($date->format('F j, Y'), $m[2]);
        $this->assertStringNotContainsString('aria-live', substr($html, strpos($html, 'data-last-updated') - 80, 200));
    }

    public function test_each_page_shows_a_valid_date_after_its_heading(): void
    {
        foreach (self::PAGES as $path => $key) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertDated($html, $key);
            $this->assertLessThan(strpos($html, 'data-last-updated'), strpos($html, '<h1'), "{$key}: the date should come after the h1.");
        }
    }

    public function test_the_business_model_page_shows_one_too(): void
    {
        $admin = User::factory()->create(['role' => Role::PlatformAdmin]);
        $html = $this->actingAs($admin)->get('/business-model')->assertOk()->getContent();
        $this->assertDated($html, 'business-model');
    }

    public function test_every_config_date_is_real_and_not_in_the_future(): void
    {
        foreach (config('localgoods.pages_updated') as $key => $date) {
            $parsed = Carbon::createFromFormat('Y-m-d', $date);
            $this->assertSame($date, $parsed->format('Y-m-d'), $key);
            $this->assertFalse($parsed->isFuture(), $key);
        }
    }

    public function test_no_view_hardcodes_a_last_updated_date(): void
    {
        foreach (File::allFiles(resource_path('views')) as $file) {
            if ($file->getFilename() === 'last-updated.blade.php') {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/Last updated:/', File::get($file->getPathname()), $file->getPathname().' should use <x-last-updated>.');
        }
    }

    public function test_the_date_is_not_hidden_in_print(): void
    {
        $css = File::get(resource_path('css/app.css'));
        $this->assertDoesNotMatchRegularExpression('/data-last-updated[^{]*\{[^}]*display:\s*none/', $css);
        $this->assertStringNotContainsString('print-hide', File::get(resource_path('views/components/last-updated.blade.php')));
    }
}
