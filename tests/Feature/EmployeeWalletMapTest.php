<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Merchant;
use App\View\Components\DistrictDiagram;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The district map at the top of "Where you can spend": the merchants the
 * employee can spend at, drawn from the stored boundary (no outside map).
 */
class EmployeeWalletMapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->withoutVite();
        $this->signIn(Role::Employee);
    }

    public function test_the_map_has_a_stop_for_each_merchant_and_each_opens_its_page(): void
    {
        $html = $this->get('/explore')->assertOk()->getContent();

        $spendable = Merchant::redeemableFor(Employee::orderBy('id')->firstOrFail())->orderBy('name')->get();
        $this->assertGreaterThan(0, $spendable->count());
        $this->assertSame($spendable->count(), substr_count($html, 'data-stop-link'));
        foreach ($spendable as $merchant) {
            $this->assertStringContainsString('data-stop="'.e($merchant->name).'"', $html);
            $this->assertStringContainsString('href="'.route('shops.show', $merchant).'" class="dd-link"', $html);
            $this->assertMatchesRegularExpression('/<li id="merchant-'.$merchant->id.'" tabindex="-1"/', $html);
            $this->assertStringContainsString(e($merchant->address), $html);
        }
        $this->assertStringContainsString('role="group"', $html);
        $this->assertStringContainsString('aria-label="Demo merchants on the map"', $html);
        $this->assertMatchesRegularExpression('#<svg[^>]*data-district-diagram[^>]*>(?:(?!</svg>).)*<a [^>]*href="[^"]*/shops/\d+"#s', $html);
        $this->assertDoesNotMatchRegularExpression('/<svg[^>]*>(?:(?!<\/svg>).)*(?:href|src)="https?:/s', str_replace('href="'.url('/'), 'href="', $html), 'no outside request in the map');
        $this->assertStringNotContainsString('Local stop', $html, 'no local stop in the wallet');
    }

    public function test_a_merchant_that_is_not_spendable_is_not_a_stop(): void
    {
        Merchant::where('name', 'Triangle Stems')->update(['live_at' => null]);

        $html = $this->get('/explore')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-stop="Triangle Stems"', $html);
        $this->assertStringContainsString('data-stop="Press Room Deli"', $html);
    }

    /** The list works alone: the map is folded under a button beside the count, and everything on it is in the list (ADR 0066 addendum). */
    public function test_the_map_is_folded_beside_the_count_and_above_the_list(): void
    {
        $html = $this->get('/explore')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<details class="explore-map" data-explore-map>/', $html);
        $this->assertGreaterThan(strpos($html, 'data-shop-count'), strpos($html, 'data-explore-map'));
        $this->assertLessThan(strpos($html, 'class="merchant-line'), strpos($html, 'data-explore-map'));
    }

    /** With many shops: no line through them all, and a name without room waits for its stop to be pointed at. */
    public function test_a_crowded_map_has_no_line_and_no_names_on_top_of_each_other(): void
    {
        $map = fn (int $many) => (new DistrictDiagram(array_map(fn (int $i) => ['name' => "Example Shop {$i}", 'lat' => 38.900 + ($i % 10) * 0.0006, 'lng' => -77.045 + intdiv($i, 10) * 0.0007, 'href' => "/shops/{$i}"], range(1, $many)), '', 'Map'));
        $this->assertFalse($map(DistrictDiagram::CROWDED)->crowded());
        $this->assertCount(0, array_filter(array_column($map(DistrictDiagram::CROWDED)->points, 'tucked')));

        $crowded = $map(100);
        $this->assertTrue($crowded->crowded());
        $this->assertCount(100, $crowded->points, 'every shop still has its stop');
        $shown = array_filter($crowded->points, fn (array $p) => ! ($p['tucked'] ?? false));
        $this->assertGreaterThan(0, count($shown));
        $this->assertLessThan(100, count($shown));
    }

    public function test_no_spendable_merchants_means_no_map_and_the_page_still_works(): void
    {
        Merchant::query()->update(['live_at' => null]);

        $html = $this->get('/explore')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-district-diagram', $html);
        $this->assertStringContainsString('Where you can spend', $html);
        $this->assertStringContainsString('No shops here match', $html);
    }

    public function test_a_merchant_without_an_address_shows_the_name_and_group_only(): void
    {
        Merchant::where('name', 'Triangle Stems')->update(['address' => '']);

        $html = $this->get('/explore')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#>Triangle Stems</a></h3>\s*<p class="text-sm text-muted"><span data-merchant-group>Shops</span></p>#', $html);
    }

    public function test_linked_stop_labels_are_placed_clear_of_each_other_and_inside_the_map(): void
    {
        $point = fn (string $name, float $x, float $y) => ['name' => $name, 'lines' => [$name], 'x' => $x, 'y' => $y, 'side' => null, 'local' => false, 'href' => '#merchant-1'];
        $placed = DistrictDiagram::placeLabels([
            $point('Connecticut Noodle Bar', 800.0, 400.0),
            $point('Seventeenth Street Kitchen', 860.0, 400.0),
            $point('Farragut Grind', 1000.0, 500.0),
        ]);

        $this->assertNotSame($placed[0]['side'], $placed[1]['side']);
        $this->assertSame('left', $placed[2]['side'], 'a label that would run off the right edge goes to the left');
        // Stops that are not linked and name no side keep the landing page default.
        $this->assertSame('right', DistrictDiagram::placeLabels([['name' => 'A', 'lines' => ['A'], 'x' => 10.0, 'y' => 10.0, 'side' => null, 'local' => false, 'href' => null]])[0]['side']);
    }
}
