<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Local Goods is for every independent business in a district, not only food.
 * The tagline lives in one config value, and wording that suggests "food only"
 * must not come back into public views, config or the README.
 */
class TaglineAndWordingTest extends TestCase
{
    use RefreshDatabase;

    /** Phrases that made Local Goods sound like a lunch app. */
    private const FOOD_ONLY = [
        'Reroute your lunch',
        'shows up at lunch',
        'cover lunch, coffee',
        'Employees get lunch or',
    ];

    public function test_the_tagline_comes_from_one_config_value_and_is_not_food_only(): void
    {
        $this->assertSame('Spend where you work.', config('localgoods.tagline'));

        config(['localgoods.tagline' => 'A test tagline.']);
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('A test tagline.', $html);
        $this->assertMatchesRegularExpression('/<meta name="description" content="[^"]*A test tagline\./', $html);
    }

    public function test_the_meta_description_names_shops_and_services(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<meta name="description" content="[^"]*independent shops and services/', $html);
    }

    public function test_food_only_phrases_are_gone_from_views_config_and_readme(): void
    {
        $files = [base_path('README.md')];
        foreach ([resource_path('views'), config_path()] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile()) {
                    $files[] = $file->getPathname();
                }
            }
        }

        foreach ($files as $path) {
            $text = preg_replace('/\s+/', ' ', file_get_contents($path));
            foreach (self::FOOD_ONLY as $phrase) {
                $this->assertStringNotContainsString($phrase, $text, "$path still says \"$phrase\"");
            }
        }
    }

    public function test_the_standard_phrase_and_a_non_food_example_are_on_the_landing_page(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('a haircut', $html);
        $this->assertStringContainsString('independent shops', $html);
    }
}
