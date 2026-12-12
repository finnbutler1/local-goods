<?php

namespace Tests\Feature;

use App\Console\Commands\AddDistrict;
use App\Enums\Role;
use App\Models\Bid;
use App\Models\District;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Payments\BidProgramFees;
use App\Services\Sandbox\Sandbox;
use App\Support\BidProgramFee;
use App\Support\HonestyLabels;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PaysBidProgramFee;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * `districts:add` (ADR 0047 step 7): a dry run writes nothing; --apply makes
 * the district (boundary bytes and their hash) and its BID, and nothing
 * else; bad files, duplicate slugs and same-world overlaps are refused;
 * --real runs on the live site since the honesty labels follow the world
 * (step 8); it never runs in a sandbox.
 */
class AddDistrictTest extends TestCase
{
    use PaysBidProgramFee, RefreshDatabase, UsesFakeStripe;

    /** Around the Navy Yard: well away from the Golden Triangle, about 0.6 km². */
    private const NAVY_YARD = [[-77.0050, 38.8720], [-76.9950, 38.8720], [-76.9950, 38.8780], [-77.0050, 38.8780], [-77.0050, 38.8720]];

    /** Most of the Golden Triangle's middle. */
    private const INSIDE_GOLDEN_TRIANGLE = [[-77.0450, 38.9000], [-77.0390, 38.9000], [-77.0390, 38.9050], [-77.0450, 38.9050], [-77.0450, 38.9000]];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->dir = sys_get_temp_dir().'/lg-districts-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir);
        config(['districts.boundary_dir' => $this->dir]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private static function properties(array $changes = []): array
    {
        return array_merge([
            'description' => 'A fictional district around the Navy Yard, for the demo only.',
            'source_name' => 'Drawn by hand for a test',
            'source_url' => 'https://example.test/navy-yard',
            'source_edited_on' => '2026-12-01',
        ], $changes);
    }

    private static function feature(array $ring = self::NAVY_YARD, array $properties = []): array
    {
        return ['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'properties' => self::properties($properties),
            'geometry' => ['type' => 'Polygon', 'coordinates' => [$ring]]]]];
    }

    private function file(string $slug, array|string $geojson): string
    {
        $bytes = is_string($geojson) ? $geojson : json_encode($geojson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        File::put("{$this->dir}/{$slug}.geojson", $bytes);

        return $bytes;
    }

    private function args(string $slug = 'navy-yard', array $changes = []): array
    {
        return array_merge(['--slug' => $slug, '--name' => 'Navy Yard Demo District', '--bid-name' => 'Navy Yard Demo BID',
            '--city' => 'Washington, DC', '--boundary' => "database/districts/{$slug}.geojson", '--demo' => true], $changes);
    }

    private function counts(): array
    {
        return [District::count(), Bid::count(), Employer::count(), Merchant::count(), User::count(), OrganizationMembership::count()];
    }

    public function test_the_dry_run_checks_everything_and_writes_nothing(): void
    {
        $this->file('navy-yard', self::feature());
        $before = $this->counts();

        $this->artisan('districts:add', $this->args())
            ->expectsOutputToContain('Dry run: nothing was changed. Would create 1 district and 1 BID (demo):')
            ->expectsOutputToContain('Navy Yard Demo District (navy-yard), 4 points')
            ->expectsOutputToContain('set Member businesses and the program start date on Program Fee')
            ->expectsOutputToContain('invite the first BID admin from /admin/invitations')
            ->assertSuccessful();

        $this->assertSame($before, $this->counts());
    }

    public function test_apply_creates_the_district_and_its_bid_and_nothing_else(): void
    {
        $bytes = $this->file('navy-yard', self::feature());
        $before = $this->counts();

        $this->artisan('districts:add', $this->args() + ['--apply' => true])->expectsOutputToContain('Created 1 district and 1 BID (demo):')->assertSuccessful();

        $district = District::where('slug', 'navy-yard')->sole();
        $this->assertSame($bytes, $district->boundary_geojson);
        $this->assertSame(hash('sha256', $bytes), $district->boundary_sha256);
        $this->assertTrue($district->is_demo);
        $this->assertNull($district->member_businesses);
        $this->assertSame('Drawn by hand for a test', $district->source_name);
        $this->assertSame('2026-12-01', $district->source_edited_on->toDateString());
        $this->assertSame(now('America/New_York')->toDateString(), $district->retrieved_on->toDateString());
        $this->assertTrue($district->boundary()->contains(38.875, -77.0));

        $bid = Bid::where('district_id', $district->id)->sole();
        $this->assertSame(['Navy Yard Demo BID', 'Washington, DC', true], [$bid->name, $bid->city, $bid->is_demo]);
        $this->assertSame([$before[0] + 1, $before[1] + 1, ...array_slice($before, 2)], $this->counts(), 'No employers, merchants, logins or memberships');
    }

    public function test_a_slug_or_name_that_exists_is_refused(): void
    {
        $this->file('golden-triangle', self::feature());
        $this->artisan('districts:add', $this->args('golden-triangle'))->expectsOutputToContain('already exists')->assertFailed();

        $this->file('navy-yard', self::feature());
        $this->artisan('districts:add', $this->args('navy-yard', ['--name' => District::orderBy('id')->value('name')]))
            ->expectsOutputToContain('already exists')->assertFailed();
    }

    public static function badFiles(): array
    {
        $poly = fn (array $coordinates) => ['type' => 'Feature', 'properties' => self::properties(), 'geometry' => ['type' => 'Polygon', 'coordinates' => $coordinates]];
        $ring = self::NAVY_YARD;

        return [
            'not JSON' => ['{nope', 'not valid JSON'],
            'a bare geometry' => [json_encode(['type' => 'Polygon', 'coordinates' => [$ring]]), 'Feature'],
            'two features' => [json_encode(['type' => 'FeatureCollection', 'features' => [$poly([$ring]), $poly([$ring])]]), 'exactly one Feature'],
            'a MultiPolygon' => [json_encode(['type' => 'Feature', 'properties' => self::properties(), 'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [[$ring]]]]), 'single Polygon'],
            'a hole' => [json_encode($poly([$ring, [[-77.001, 38.874], [-76.999, 38.874], [-76.999, 38.876], [-77.001, 38.874]]])), 'one ring'],
            'not closed' => [json_encode($poly([array_slice($ring, 0, 4)])), 'points'],
            'not closed, enough points' => [json_encode($poly([[...array_slice($ring, 0, 4), [-77.0049, 38.8721]]])), 'not closed'],
            'too few points' => [json_encode($poly([[[-77.005, 38.872], [-76.995, 38.872], [-77.005, 38.872]]])), 'points'],
            'outside DC' => [json_encode($poly([[[-77.20, 38.80], [-77.19, 38.80], [-77.19, 38.81], [-77.20, 38.81], [-77.20, 38.80]]])), 'outside the DC area'],
            'not numbers' => [json_encode($poly([[['a', 'b'], ...array_slice($ring, 1)]])), 'not a pair of numbers'],
            'too small' => [json_encode($poly([[[-77.0000, 38.8750], [-76.9999, 38.8750], [-76.9999, 38.8751], [-77.0000, 38.8751], [-77.0000, 38.8750]]])), 'between'],
            'too big' => [json_encode($poly([[[-77.10, 38.80], [-76.91, 38.80], [-76.91, 38.99], [-77.10, 38.99], [-77.10, 38.80]]])), 'between'],
            'crosses itself' => [json_encode($poly([[[-77.005, 38.872], [-76.995, 38.878], [-76.995, 38.872], [-77.005, 38.878], [-77.005, 38.872]]])), 'crosses itself'],
        ];
    }

    #[DataProvider('badFiles')]
    public function test_a_bad_boundary_file_is_refused(string $bytes, string $says): void
    {
        $this->file('navy-yard', $bytes);
        $before = $this->counts();

        $this->artisan('districts:add', $this->args() + ['--apply' => true])->expectsOutputToContain($says)->assertFailed();
        $this->assertSame($before, $this->counts());
    }

    public static function badProperties(): array
    {
        return [
            'no description' => [['description' => ''], '"description"'],
            'no source name' => [['source_name' => '  '], '"source_name"'],
            'no source url' => [['source_url' => null], '"source_url"'],
            'no source date' => [['source_edited_on' => ''], '"source_edited_on"'],
            'http source' => [['source_url' => 'http://example.test/x'], 'https'],
            'not a date' => [['source_edited_on' => '2026-13-40'], 'source_edited_on'],
            'a demo description that doesn\'t say fictional' => [['description' => 'The Navy Yard district.'], 'fictional'],
        ];
    }

    #[DataProvider('badProperties')]
    public function test_missing_or_bad_provenance_is_refused_even_in_the_dry_run(array $changes, string $says): void
    {
        $this->file('navy-yard', self::feature(self::NAVY_YARD, $changes));

        $this->artisan('districts:add', $this->args())->expectsOutputToContain($says)->assertFailed();
    }

    public function test_the_boundary_must_be_the_slugs_file_in_database_districts(): void
    {
        $this->file('navy-yard', self::feature());
        $this->artisan('districts:add', $this->args('navy-yard', ['--boundary' => 'data/sources/golden_triangle_bid.geojson']))
            ->expectsOutputToContain('--boundary must be database/districts/navy-yard.geojson')->assertFailed();
        $this->artisan('districts:add', $this->args('other-place'))->expectsOutputToContain('There is no boundary file')->assertFailed();
    }

    public function test_exactly_one_world_is_given(): void
    {
        $this->file('navy-yard', self::feature());
        $this->artisan('districts:add', array_diff_key($this->args(), ['--demo' => 1]))->expectsOutputToContain('exactly one of --demo or --real')->assertFailed();
        $this->artisan('districts:add', $this->args() + ['--real' => true])->expectsOutputToContain('exactly one of --demo or --real')->assertFailed();
    }

    public function test_an_overlap_with_the_same_world_is_refused_and_with_the_other_world_allowed(): void
    {
        $this->file('gt-copy', self::feature(self::INSIDE_GOLDEN_TRIANGLE));
        $this->artisan('districts:add', $this->args('gt-copy') + ['--apply' => true])
            ->expectsOutputToContain('overlaps '.District::where('slug', 'golden-triangle')->value('name'))->assertFailed();
        $this->assertFalse(District::where('slug', 'gt-copy')->exists());

        // Decision 3: a real Golden Triangle program may share the demo boundary.
        $real = array_diff_key($this->args('gt-copy'), ['--demo' => 1]) + ['--real' => true, '--apply' => true];
        $this->file('gt-copy', self::feature(self::INSIDE_GOLDEN_TRIANGLE, ['description' => 'The real program, same streets.']));
        $this->artisan('districts:add', $real)->assertSuccessful();
        $this->assertFalse(District::where('slug', 'gt-copy')->sole()->is_demo);

        // A second real one there now overlaps the first real one.
        $this->file('gt-again', self::feature(self::INSIDE_GOLDEN_TRIANGLE, ['description' => 'Again.']));
        $this->artisan('districts:add', array_merge($real, ['--slug' => 'gt-again', '--name' => 'Another Name', '--boundary' => 'database/districts/gt-again.geojson']))
            ->expectsOutputToContain('another real district')->assertFailed();
    }

    /** Since step 8 the honesty labels follow the world, so --real runs on the live site too. */
    public function test_real_and_demo_both_run_on_the_live_site_now_that_the_labels_follow_the_world(): void
    {
        $this->assertTrue(HonestyLabels::followTheWorld());
        $this->file('navy-yard', self::feature());
        $this->app['env'] = 'production';
        $this->assertTrue(app()->isProduction());

        $real = array_diff_key($this->args(), ['--demo' => 1]) + ['--real' => true, '--apply' => true];
        $this->artisan('districts:add', $real)->doesntExpectOutputToContain(AddDistrict::REAL_LOCKED)->assertSuccessful();
        $district = District::where('slug', 'navy-yard')->sole();
        $this->assertFalse($district->is_demo);
        $this->assertNull($district->employer_signup_opened_at, 'A new real district is closed to employer sign-up until the platform admin opens it');
    }

    public function test_it_never_runs_in_a_sandbox(): void
    {
        $this->file('navy-yard', self::feature());
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection(Sandbox::CONNECTION);
        try {
            $this->artisan('districts:add', $this->args() + ['--apply' => true])->expectsOutputToContain(AddDistrict::IN_SANDBOX)->assertFailed();
        } finally {
            DB::setDefaultConnection($default);
        }
        $this->assertFalse(District::where('slug', 'navy-yard')->exists());
    }

    public function test_a_new_district_with_no_member_count_charges_nothing_until_it_is_set(): void
    {
        $this->file('navy-yard', self::feature());
        $this->artisan('districts:add', $this->args() + ['--apply' => true])->assertSuccessful();
        $district = District::where('slug', 'navy-yard')->sole();
        $admin = User::factory()->role(Role::BidAdmin)->withoutMembership()->create();
        OrganizationMembership::ensure($admin, Role::BidAdmin, $district);

        $this->actingAs($admin)->get(route('bid-admin.program-fee'))->assertOk()->assertSee(BidProgramFee::MEMBERS_NOT_SET);

        $this->fakeStripe();
        $this->switchOnBidFee();
        try {
            app(BidProgramFees::class)->request($district, $admin);
            $this->fail('a checkout without a member count');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(BidProgramFee::MEMBERS_NOT_SET, $e->getMessage());
        }
    }
}
