<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\DistrictSignupChange;
use App\Services\Employers\DistrictSignupSettings;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesEmployerApplications;
use Tests\TestCase;

/**
 * Which districts take merchant applications (ADR 0047 step 9): the
 * platform admin opens or closes one, real or demo, with a reason, on the
 * Employer Applications page, logged append-only beside the employer
 * sign-up switch with kind "merchant". Nobody else can.
 */
class MerchantApplicationOpenSwitchTest extends TestCase
{
    use FakesDcAddresses;
    use MakesEmployerApplications;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_the_demo_district_starts_open_and_real_districts_closed(): void
    {
        $this->assertTrue(District::default()->isOpenToMerchantApplications());
        $real = $this->realDistrict(open: false);
        $this->assertFalse($real->isOpenToMerchantApplications());
        $this->assertSame([District::default()->id], District::openToMerchantApplications()->pluck('id')->all());
    }

    public function test_only_the_platform_admin_opens_and_closes_it_with_a_reason_and_it_is_logged(): void
    {
        $real = $this->realDistrict(open: false, slug: 'gt-shops');
        $admin = $this->platformAdmin();

        $this->actingAs($this->bidAdminOf($real))->post(route('bid-admin.merchant-signup', $real), ['open' => 1, 'reason' => 'Pilot agreed.'])->assertNotFound();
        $this->assertNull($real->fresh()->merchant_applications_opened_at);

        $this->actingAs($admin)->post(route('bid-admin.merchant-signup', $real), ['open' => 1, 'reason' => 'x'])->assertSessionHasErrors('reason', null, 'merchant-signup');
        $this->actingAs($admin)->post(route('bid-admin.merchant-signup', $real), ['open' => 1, 'reason' => 'The BID agreed to a pilot.'])
            ->assertRedirect(route('bid-admin.employer-applications').'#merchant-districts')->assertSessionHas('status');
        $this->assertNotNull($real->fresh()->merchant_applications_opened_at);
        $this->assertNull($real->fresh()->employer_signup_opened_at, 'The employer switch is separate');

        $this->actingAs($admin)->post(route('bid-admin.merchant-signup', $real), ['open' => 1, 'reason' => 'Again.'])
            ->assertSessionHas('error', sprintf(DistrictSignupSettings::ALREADY, 'open'));
        $this->actingAs($admin)->post(route('bid-admin.merchant-signup', $real), ['open' => 0, 'reason' => 'Pilot paused.'])->assertSessionHas('status');
        $this->assertNull($real->fresh()->merchant_applications_opened_at);

        $log = DistrictSignupChange::where('district_id', $real->id)->orderBy('id')->get();
        $this->assertSame([DistrictSignupChange::OPENED, DistrictSignupChange::CLOSED], $log->pluck('action')->all());
        $this->assertSame([DistrictSignupChange::KIND_MERCHANT], $log->pluck('kind')->unique()->values()->all());
        $this->assertSame($admin->id, (int) $log->first()->changed_by_user_id);
        $this->assertSame('The BID agreed to a pilot.', $log->first()->reason);
    }

    public function test_the_demo_district_can_be_closed_and_reopened_but_not_opened_to_employer_sign_up(): void
    {
        $demo = District::default();
        $admin = $this->platformAdmin();

        $this->actingAs($admin)->post(route('bid-admin.merchant-signup', $demo), ['open' => 0, 'reason' => 'Closing for a week.'])->assertSessionHas('status');
        $this->assertFalse($demo->fresh()->isOpenToMerchantApplications());
        $this->actingAs($admin)->post(route('bid-admin.merchant-signup', $demo), ['open' => 1, 'reason' => 'Open again.'])->assertSessionHas('status');
        $this->assertTrue($demo->fresh()->isOpenToMerchantApplications());

        $this->actingAs($admin)->post(route('bid-admin.employer-signup', $demo), ['open' => 1, 'reason' => 'Try the demo.'])
            ->assertSessionHas('error', DistrictSignupSettings::DEMO_DISTRICT);
        $this->assertSame(0, DistrictSignupChange::where('kind', DistrictSignupChange::KIND_EMPLOYER)->count());
    }

    public function test_the_settings_page_lists_every_district_for_the_platform_admin_only(): void
    {
        $real = $this->realDistrict(open: false, slug: 'gt-list');

        $this->actingAs($this->platformAdmin())->get(route('bid-admin.employer-applications'))->assertOk()
            ->assertSee('Which districts take merchant applications')
            ->assertSee('data-merchant-district="'.District::default()->slug.'"', false)
            ->assertSee('data-merchant-district="'.$real->slug.'"', false)
            ->assertSee('Close to merchant applications')
            ->assertSee('Open to merchant applications');

        $this->actingAs($this->bidAdminOf(District::default()))->get(route('bid-admin.employer-applications'))->assertOk()
            ->assertDontSee('Which districts take merchant applications');
    }
}
