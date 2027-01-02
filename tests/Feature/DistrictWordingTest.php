<?php

namespace Tests\Feature;

use App\Enums\Role;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\TwoTenants;
use Tests\TestCase;

/**
 * Signed-in wording comes from the district (ADR 0047 step 4): the header
 * line, the wallet's map and list, the employer's lede and the public
 * /district page. The demo district's pages read exactly as before.
 */
class DistrictWordingTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate, TwoTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();
    }

    public function test_the_demo_districts_pages_read_as_before(): void
    {
        $this->actingAs($this->tenantUser('A', Role::BidAdmin))->get('/bid-admin/corrections')->assertOk()
            ->assertSee('Golden Triangle BID · Washington, DC');
        $this->actingAs($this->tenantUser('A', Role::EmployerAdmin))->get('/employer')->assertOk()
            ->assertSee('Meridian Policy Group · Golden Triangle BID')
            ->assertSee('how much was spent at independent Golden Triangle businesses.');
        $this->actingAs($this->tenantUser('A', Role::Employee))->get('/explore')->assertOk()
            ->assertSee('Independent shops and services in the Golden Triangle BID that take your credits. All are fictional in this demo.')
            ->assertSee('Map of the Golden Triangle district with', false)
            ->assertSee('K ST NW');
        $this->actingAs($this->signIn(Role::PlatformAdmin))->get('/bid-admin/fees')->assertOk()
            ->assertSee('Golden Triangle BID · Washington, DC');
    }

    public function test_another_districts_pages_name_their_own_district(): void
    {
        $m = self::MARKER_B;
        $this->actingAs($this->tenantUser('B', Role::BidAdmin))->get('/bid-admin/corrections')->assertOk()
            ->assertSee("{$m} BID BID · {$m} City");
        $this->actingAs($this->tenantUser('B', Role::EmployerAdmin))->get('/employer')->assertOk()
            ->assertSee("{$m} Employer · {$m} District")
            ->assertSee("how much was spent at independent {$m} BID businesses.");
        $this->actingAs($this->tenantUser('B', Role::Employee))->get('/explore')->assertOk()
            ->assertSee("Independent shops and services in the {$m} District that take your credits.")
            ->assertSee("Map of the {$m} BID district with 1 shops", false)
            ->assertDontSee('K ST NW');
        $this->actingAs($this->tenantUser('B', Role::Merchant))->get('/merchant')->assertOk()
            ->assertSee("{$m} Cafe · {$m} District");
    }

    public function test_the_public_district_page_shows_the_logins_own_district(): void
    {
        $this->get('/district')->assertOk()->assertSee('<h1 class="page-title">Golden Triangle BID</h1>', false);

        foreach ([Role::BidAdmin, Role::EmployerAdmin, Role::Employee, Role::Merchant] as $role) {
            $this->actingAs($this->tenantUser('B', $role))->get('/district')->assertOk()
                ->assertSee('<h1 class="page-title">'.self::MARKER_B.' District</h1>', false)
                ->assertSee(self::MARKER_B.' Cafe')
                ->assertDontSee('Farragut Grind');
            $this->actingAs($this->tenantUser('A', $role))->get('/district')->assertOk()
                ->assertSee('<h1 class="page-title">Golden Triangle BID</h1>', false)
                ->assertDontSee(self::MARKER_B.' Cafe');
        }
        // The platform admin and the signed-out page: the demo district.
        $this->actingAs($this->signIn(Role::PlatformAdmin))->get('/district')->assertOk()->assertSee('Farragut Grind');
    }
}
