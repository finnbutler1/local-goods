<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Support\CurrentOrganization;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\TwoTenants;
use Tests\TestCase;

/**
 * The platform admin's district picker on one-district BID pages (ADR 0047
 * step 7): plain links with ?district=<slug>, remembered for the session;
 * the demo district by default. BID admins and judges never see it, and
 * ?district= changes nothing for them.
 */
class PlatformDistrictPickerTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SeedsOnAFixedDate, TwoTenants;

    private const PAGES = ['bid-admin.participation', 'bid-admin.impact', 'bid-admin.partnership', 'bid-admin.program-fee', 'bid-admin.merchants', 'bid-admin.people'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();
    }

    public function test_the_platform_admin_switches_district_on_every_one_district_page(): void
    {
        $this->signIn(Role::PlatformAdmin);
        $b = $this->tenants['B']['district'];

        foreach (self::PAGES as $route) {
            $this->get(route($route))->assertOk()->assertSee('Viewing: Golden Triangle (demo)')
                ->assertSee('aria-label="Choose a district"', false)->assertSee('?district='.$b->slug, false);
            $this->get(route($route, ['district' => $b->slug]))->assertOk()
                ->assertSee('Viewing: '.self::MARKER_B.' BID (real)')->assertDontSee('Viewing: Golden Triangle');
            $this->get(route($route, ['district' => 'golden-triangle']))->assertOk()->assertSee('Viewing: Golden Triangle (demo)');
        }
    }

    public function test_the_choice_is_remembered_across_pages_and_the_csv_follows_it(): void
    {
        $this->signIn(Role::PlatformAdmin);
        $b = $this->tenants['B']['district'];

        $this->get(route('bid-admin.partnership', ['district' => $b->slug]))->assertOk()->assertSee(self::MARKER_B.' data terms');
        $this->assertSame($b->id, session(CurrentOrganization::PLATFORM_DISTRICT_KEY));
        $this->get(route('bid-admin.impact'))->assertOk()->assertSee('Viewing: '.self::MARKER_B.' BID (real)');
        $this->assertStringContainsString($b->slug.'-impact', (string) $this->get(route('bid-admin.impact.csv'))->assertOk()->headers->get('content-disposition'));

        $this->assertStringContainsString('golden-triangle-impact', (string) $this->get(route('bid-admin.impact.csv', ['district' => 'golden-triangle']))->headers->get('content-disposition'));
        $this->get(route('bid-admin.partnership', ['district' => 'no-such-place']))->assertOk()->assertSee('Viewing: Golden Triangle (demo)');
    }

    public function test_bid_admins_and_judges_get_no_picker_and_district_changes_nothing(): void
    {
        $a = $this->tenantUser('A', Role::BidAdmin);
        $b = $this->tenants['B']['district'];
        $judge = User::factory()->role(Role::Judge)->create();

        foreach ([$a, $judge] as $user) {
            $this->actingAs($user);
            foreach (self::PAGES as $route) {
                // The feedback form's page_url echoes the address asked for: not data.
                $body = str_replace('?district='.$b->slug, '', $this->get(route($route, ['district' => $b->slug]))->assertOk()->getContent());
                $this->assertStringNotContainsString('data-district-picker', $body, $route);
                $this->assertStringNotContainsStringIgnoringCase(self::MARKER_B, $body, "{$route}: still their own district");
            }
            $disposition = (string) $this->get(route('bid-admin.impact.csv', ['district' => $b->slug]))->headers->get('content-disposition');
            $this->assertStringNotContainsString($b->slug, $disposition);
            $this->assertNull(session(CurrentOrganization::PLATFORM_DISTRICT_KEY));
        }
    }
}
