<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Bid;
use App\Models\CreditPurchase;
use App\Models\DemoActivityAction;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\DemoResetter;
use App\Services\Fraud\CollusionExample;
use App\Support\Confirmations;
use App\Support\CurrentOrganization;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\RunsDemoActivity;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Demo-only machinery touches demo rows only (ADR 0047 §7, step 3): the
 * judges' "view as" fallbacks, the demo activity generator, the collusion
 * example, Reset demo, Demo Tools and the demo activity page. Each test
 * builds a real organization (is_demo false) next to the demo world, and
 * where it matters, with lower ids than the demo rows, so a "first row"
 * shortcut would pick the real one.
 */
class DemoMachineryWorldTest extends TestCase
{
    use DuringJudging, RefreshDatabase, RunsDemoActivity, SeedsOnAFixedDate, UsesFakeStripe;

    /** @var array{district: District, bid: Bid, employer: Employer, employee: Employee, merchant: Merchant} */
    private array $real;

    /** A real district with its BID, employer, employee and live merchant (created before the seed: lower ids). */
    private function buildRealWorld(): void
    {
        $geojson = json_encode(['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'properties' => ['name' => 'Real'],
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[-77.0100, 38.8930], [-77.0000, 38.8930], [-77.0000, 38.9020], [-77.0100, 38.9020], [-77.0100, 38.8930]]]]]]]);
        $district = District::create(['name' => 'Real District Synthetic', 'slug' => 'real-synthetic', 'boundary_geojson' => $geojson,
            'boundary_sha256' => hash('sha256', $geojson), 'description' => 'Synthetic.', 'source_name' => 'Synthetic',
            'source_url' => 'https://example.test/real', 'source_edited_on' => '2026-10-01', 'retrieved_on' => '2026-10-01']);
        $bid = Bid::create(['name' => 'Real BID Synthetic', 'city' => 'Washington, DC', 'district_id' => $district->id]);
        $employer = Employer::create(['bid_id' => $bid->id, 'district_id' => $district->id, 'name' => config('demo.accounts.employer_admin.business'),
            'monthly_allowance_cents' => 5000, 'staff_count' => 5]);
        $employee = Employee::create(['employer_id' => $employer->id, 'display_name' => 'Real Person Synthetic']);
        $merchant = Merchant::create(['bid_id' => $bid->id, 'name' => config('demo.accounts.merchant.business'), 'category' => 'cafe',
            'address' => '50 Massachusetts Ave NE', 'district_id' => $district->id, 'latitude' => 38.8976, 'longitude' => -77.0062,
            'district_approved_at' => now(), 'live_at' => now()]);

        $this->assertFalse($employer->fresh()->is_demo);
        $this->assertFalse($merchant->fresh()->is_demo);
        $this->real = compact('district', 'bid', 'employer', 'employee', 'merchant');
    }

    private function seedWithTheRealWorldFirst(): void
    {
        $this->seedOnAFixedDate();
        $this->buildRealWorld();
        $this->seed(DatabaseSeeder::class);
    }

    private function realBidAdmin(): User
    {
        $user = User::factory()->role(Role::BidAdmin)->withoutMembership()->create();
        OrganizationMembership::ensure($user, Role::BidAdmin, $this->real['district']);

        return $user;
    }

    public function test_the_judges_view_the_demo_world_even_when_a_real_row_comes_first(): void
    {
        $this->seedWithTheRealWorldFirst();

        $this->assertTrue(CurrentOrganization::demoEmployer()->is_demo);
        $this->assertTrue(CurrentOrganization::demoEmployee()->employer->is_demo);
        $this->assertSame('Farragut Grind', CurrentOrganization::demoMerchant()->name);
        $this->assertTrue(CurrentOrganization::demoMerchant()->is_demo);
        $this->assertTrue(CurrentOrganization::demoDistrict()->is_demo);

        $this->signIn(Role::Judge);
        $this->get('/employee')->assertOk()->assertSee('Farragut Grind')->assertDontSee('Real Person Synthetic')->assertDontSee('Real District Synthetic');
        $this->get('/merchant')->assertOk()->assertDontSee('50 Massachusetts Ave NE');
        $this->assertNotSame($this->real['employer']->id, CurrentOrganization::demoEmployer()->id, 'Same name, but the demo one');
    }

    public function test_the_generator_never_touches_a_real_employer_or_merchant(): void
    {
        $this->seedOnAFixedDate();
        $this->buildRealWorld();
        $this->startDemoActivity();

        $this->runDay('2026-10-26');

        $this->assertGreaterThan(0, DemoActivityAction::count(), 'The generator ran');
        $this->assertSame(0, CreditPurchase::where('employer_id', $this->real['employer']->id)->count());
        $this->assertSame(0, Redemption::where('merchant_id', $this->real['merchant']->id)->count());
        $this->assertSame(0, Redemption::where('employee_id', $this->real['employee']->id)->count());
        $this->assertSame(0, DB::table('credit_allocations')->where('employee_id', $this->real['employee']->id)->count());
        $this->assertSame(0, DemoActivityAction::where('employee_id', $this->real['employee']->id)->count());
    }

    public function test_a_real_bid_admin_cant_run_the_collusion_example_and_nothing_changes(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildRealWorld();
        $this->app->instance(ClaudeClient::class, $claude = FakeClaudeClient::verdict(90, 'hold'));
        $redemptions = Redemption::count();

        $this->actingAs($this->realBidAdmin())->get('/bid-admin')->assertOk()->assertDontSee('Run a collusion example');
        $this->post('/bid-admin/collusion-example')->assertNotFound();
        $this->assertSame($redemptions, Redemption::count());
        $this->assertCount(0, $claude->calls);

        try {
            app(CollusionExample::class)->run($this->real['district']);
            $this->fail('The example must refuse a real district');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(CollusionExample::NOT_DEMO, $e->getMessage());
        }

        // The platform admin runs it in the demo district, at the demo merchant.
        $this->signIn(Role::PlatformAdmin);
        $this->get('/bid-admin')->assertOk()->assertSee('Run a collusion example');
        $this->post('/bid-admin/collusion-example')->assertRedirect();
        $made = Redemption::orderByDesc('id')->firstOrFail();
        $this->assertSame($redemptions + 1, Redemption::count());
        $this->assertTrue($made->merchant->is_demo);
        $this->assertTrue($made->employee->employer->is_demo);
    }

    public function test_reset_demo_refuses_once_a_real_organization_exists_and_changes_nothing(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildRealWorld();
        $counts = fn () => collect(DemoResetter::DEMO_TABLES)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
        $before = $counts();

        $this->signIn(Role::PlatformAdmin);
        $this->post('/bid-admin/reset', ['confirmed' => Confirmations::RESET_DEMO])
            ->assertRedirect(route('bid-admin.dashboard'))->assertSessionHas('error', DemoResetter::REAL_ORGANIZATIONS_EXIST);
        $this->assertSame($before, $counts());

        try {
            app(DemoResetter::class)->reset();
            $this->fail('Reset demo must refuse');
        } catch (RuntimeException $e) {
            $this->assertSame(DemoResetter::REAL_ORGANIZATIONS_EXIST, $e->getMessage());
        }
        $this->assertSame($before, $counts());
        $this->assertTrue(Employer::whereKey($this->real['employer']->id)->exists());
    }

    public function test_demo_tools_and_the_demo_activity_page_are_for_the_demo_world_only(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildRealWorld();

        $this->signIn(Role::Employee);
        $this->get('/employee')->assertOk()->assertSee('Demo Tools');
        $this->get('/employee/demo-tools')->assertOk();

        $user = User::factory()->role(Role::Employee)->create(['name' => 'Real Person Synthetic']);
        $this->real['employee']->update(['user_id' => $user->id]);
        OrganizationMembership::ensure($user, Role::Employee, $this->real['employer']);
        $this->actingAs($user)->get('/employee')->assertOk()->assertDontSee('Demo Tools');
        $this->get('/employee/demo-tools')->assertNotFound();

        $this->actingAs($this->realBidAdmin())->get('/bid-admin/demo-activity')->assertOk()->assertSee('data-demo-activity-elsewhere', false);
        $demoAdmin = User::factory()->role(Role::BidAdmin)->create();
        OrganizationMembership::ensure($demoAdmin, Role::BidAdmin, District::default());
        $this->actingAs($demoAdmin)->get('/bid-admin/demo-activity')->assertOk()->assertDontSee('data-demo-activity-elsewhere', false);
    }

    public function test_the_seed_and_the_demo_logins_build_into_the_demo_world_only(): void
    {
        $this->seedOnAFixedDate();
        $this->buildRealWorld();
        // The demo logins exist before the seed links them (as demo:seed-accounts makes them on a deploy).
        User::factory()->role(Role::Employee)->create(['email' => config('demo.accounts.employee.email')]);
        User::factory()->role(Role::Merchant)->create(['email' => config('demo.accounts.merchant.email')]);
        $this->seed(DatabaseSeeder::class);
        $this->assertTrue(User::where('email', config('demo.accounts.employee.email'))->firstOrFail()->employee->employer->is_demo);
        $this->assertTrue(User::where('email', config('demo.accounts.merchant.email'))->firstOrFail()->merchant->is_demo);

        $this->assertSame(0, Employer::where('is_demo', true)->where('id', $this->real['employer']->id)->count());
        $this->assertNull($this->real['employee']->fresh()->user_id, 'No demo login takes a real wallet');
        $this->assertNull($this->real['merchant']->fresh()->user_id, 'No demo login takes a real shop');

        // The seed refuses to build into a district that isn't the demo one.
        DB::table('districts')->where('slug', config('districts.default_slug'))->update(['is_demo' => false]);
        try {
            (new DatabaseSeeder)->run();
            $this->fail('The seed must refuse a real default district');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('is not the demo district', $e->getMessage());
        }
    }
}
