<?php

namespace Tests\Feature;

use App\Models\Bid;
use App\Models\District;
use App\Models\Employer;
use App\Models\Merchant;
use App\Services\Districts\DemoWorld;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use PDO;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/**
 * The district decides the world (ADR 0047 step 3, DemoWorld): every BID,
 * employer and merchant has its district's is_demo, in the seeded demo
 * world and in the sandbox template, and no save can make them differ.
 */
class DemoWorldConsistencyTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate, UsesSandboxes;

    private const ORGANIZATIONS = ['bids', 'employers', 'merchants'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_every_seeded_row_is_demo_and_matches_its_district(): void
    {
        $this->assertSame([], $this->mismatches($this->app['db']->connection()->getPdo()));
        $this->assertSame(0, District::where('is_demo', false)->count());
        foreach ([Bid::class, Employer::class, Merchant::class] as $model) {
            $this->assertGreaterThan(0, $model::count());
            $this->assertSame(0, $model::where('is_demo', false)->count(), $model);
        }
    }

    public function test_every_row_of_the_sandbox_template_is_demo_and_matches_its_district(): void
    {
        $pdo = new PDO('sqlite:'.self::template());

        $this->assertSame([], $this->mismatches($pdo));
        foreach (['districts', ...self::ORGANIZATIONS] as $table) {
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM {$table} WHERE is_demo = 0")->fetchColumn(), $table);
            $this->assertGreaterThan(0, (int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn(), $table);
        }
    }

    public function test_a_new_row_takes_its_districts_world(): void
    {
        $real = $this->realDistrict();
        $demo = District::default();

        $this->assertFalse(Bid::create(['name' => 'Real BID Synthetic', 'city' => 'Washington, DC', 'district_id' => $real->id])->fresh()->is_demo);
        $this->assertFalse($this->employer(['district_id' => $real->id])->fresh()->is_demo);
        $this->assertTrue($this->employer(['district_id' => $demo->id])->fresh()->is_demo);
        $this->assertTrue($this->merchant(['district_id' => $demo->id])->fresh()->is_demo);
        $this->assertFalse($this->merchant(['district_id' => $real->id])->fresh()->is_demo);
    }

    public function test_a_row_with_no_district_is_real_unless_told_and_takes_its_first_districts_world(): void
    {
        $loose = $this->employer();
        $this->assertFalse($loose->is_demo);
        $this->assertFalse($loose->fresh()->is_demo);

        $loose->update(['district_id' => District::default()->id]);
        $this->assertTrue($loose->fresh()->is_demo, 'Its first district gives it a world');

        $merchant = $this->merchant(['is_demo' => true]);
        $this->assertTrue($merchant->fresh()->is_demo);
    }

    public function test_a_save_that_mixes_the_worlds_is_refused(): void
    {
        $real = $this->realDistrict();
        $demo = District::default();

        $this->refused(fn () => $this->employer(['district_id' => $demo->id, 'is_demo' => false]));
        $this->refused(fn () => $this->merchant(['district_id' => $real->id, 'is_demo' => true]));

        $grind = Merchant::where('name', 'Farragut Grind')->firstOrFail();
        $this->refused(fn () => $grind->update(['is_demo' => false]));
        $this->refused(fn () => Employer::orderBy('id')->firstOrFail()->update(['district_id' => $real->id]));
        $this->refused(fn () => Bid::orderBy('id')->firstOrFail()->update(['is_demo' => false]));

        $this->assertSame(0, Employer::where('is_demo', false)->count() + Merchant::where('is_demo', false)->count());
        $this->assertSame([], $this->mismatches($this->app['db']->connection()->getPdo()));
    }

    public function test_a_districts_world_changes_only_while_nothing_belongs_to_it(): void
    {
        $this->refused(fn () => District::default()->update(['is_demo' => false]), DemoWorld::DISTRICT_IN_USE);
        $this->assertTrue(District::default()->is_demo);

        $empty = $this->realDistrict();
        $empty->update(['is_demo' => true]);
        $this->assertTrue($empty->fresh()->is_demo);
    }

    /** @return list<string> "<table> #id" whose is_demo differs from its district's */
    private function mismatches(PDO $pdo): array
    {
        $found = [];
        foreach (self::ORGANIZATIONS as $table) {
            $rows = $pdo->query("SELECT t.id FROM {$table} t JOIN districts d ON d.id = t.district_id WHERE t.is_demo <> d.is_demo")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $id) {
                $found[] = "{$table} #{$id}";
            }
        }

        return $found;
    }

    private function refused(callable $save, string $message = DemoWorld::MISMATCH): void
    {
        try {
            $save();
            $this->fail('The save should be refused');
        } catch (LogicException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    private function realDistrict(): District
    {
        $geojson = json_encode(['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'properties' => ['name' => 'Real'],
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[-77.0100, 38.8930], [-77.0000, 38.8930], [-77.0000, 38.9020], [-77.0100, 38.9020], [-77.0100, 38.8930]]]]]]]);

        return District::create(['name' => 'Real District Synthetic', 'slug' => 'real-synthetic', 'boundary_geojson' => $geojson,
            'boundary_sha256' => hash('sha256', $geojson), 'description' => 'Synthetic.', 'source_name' => 'Synthetic',
            'source_url' => 'https://example.test/real', 'source_edited_on' => '2026-10-01', 'retrieved_on' => '2026-10-01']);
    }

    private function employer(array $attributes = []): Employer
    {
        return Employer::create(['bid_id' => Bid::orderBy('id')->value('id'), 'name' => 'World Test Employer Synthetic',
            'monthly_allowance_cents' => 1000, 'staff_count' => 3, ...$attributes]);
    }

    private function merchant(array $attributes = []): Merchant
    {
        return Merchant::create(['bid_id' => Bid::orderBy('id')->value('id'), 'name' => 'World Test Cafe Synthetic',
            'category' => 'cafe', 'address' => '1 Test St NW', ...$attributes]);
    }
}
