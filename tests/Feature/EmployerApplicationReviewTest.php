<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\District;
use App\Models\DistrictSignupChange;
use App\Models\Employer;
use App\Models\EmployerApplication;
use App\Models\Invitation;
use App\Services\Employers\DistrictSignupSettings;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesEmployerApplications;
use Tests\TestCase;

/**
 * Who reviews an employer application (ADR 0047 step 8): the district's
 * BID admin, only when the district has a BID row; the platform admin any.
 * Another district's application is 404. Approve and decline ask first,
 * need a reason, and use their own error bags.
 */
class EmployerApplicationReviewTest extends TestCase
{
    use FakesDcAddresses;
    use MakesEmployerApplications;
    use RefreshDatabase;

    private District $district;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();
        $this->district = $this->realDistrict();
    }

    private function approvePost(EmployerApplication $a, string $reason = 'Office checked, welcome aboard.'): array
    {
        return ['reason' => $reason, 'confirmed' => Confirmations::APPROVE_EMPLOYER_APPLICATION];
    }

    public function test_the_districts_bid_admin_sees_and_decides_their_own_district_only(): void
    {
        [$mine] = $this->submitEmployerApplication($this->district);
        $other = $this->realDistrict(slug: 'gt-other');
        [$theirs] = $this->submitEmployerApplication($other, ['organization_name' => 'Other District Org', 'contact_email' => 'hr@other.example']);
        $admin = $this->bidAdminOf($this->district);

        $this->actingAs($admin)->get(route('bid-admin.employer-applications'))->assertOk()
            ->assertSee('Calloway &amp; Finch LLP', false)->assertDontSee('Other District Org');
        $this->actingAs($admin)->get(route('bid-admin.employer-applications.show', $mine))->assertOk();
        $this->actingAs($admin)->get(route('bid-admin.employer-applications.show', $theirs))->assertNotFound();
        $this->actingAs($admin)->post(route('bid-admin.employer-applications.approve', $theirs), $this->approvePost($theirs))->assertNotFound();
        $this->actingAs($admin)->post(route('bid-admin.employer-applications.decline', $theirs), ['reason' => 'Not ours to decide.', 'confirmed' => Confirmations::DECLINE_EMPLOYER_APPLICATION])->assertNotFound();
        $this->assertSame(EmployerApplication::APPLIED, $theirs->fresh()->status);
        $this->assertSame(0, Employer::where('name', 'Other District Org')->count());

        $this->actingAs($admin)->post(route('bid-admin.employer-applications.approve', $mine), $this->approvePost($mine))->assertRedirect();
        $this->assertSame(EmployerApplication::APPROVED, $mine->fresh()->status);
    }

    public function test_the_demo_districts_bid_admin_cant_see_a_real_districts_applications(): void
    {
        [$application] = $this->submitEmployerApplication($this->district);
        $this->actingAs($this->signIn(Role::BidAdmin))->get(route('bid-admin.employer-applications.show', $application))->assertNotFound();
        $this->actingAs($this->signIn(Role::BidAdmin))->get(route('bid-admin.employer-applications'))->assertOk()->assertDontSee('Calloway');
    }

    public function test_the_platform_admin_sees_every_district_and_filters_by_one(): void
    {
        [$a] = $this->submitEmployerApplication($this->district);
        $other = $this->realDistrict(slug: 'gt-other');
        $this->submitEmployerApplication($other, ['organization_name' => 'Other District Org', 'contact_email' => 'hr@other.example']);
        $admin = $this->platformAdmin();

        $this->actingAs($admin)->get(route('bid-admin.employer-applications'))->assertOk()->assertSee('Calloway &amp; Finch LLP', false)->assertSee('Other District Org');
        $this->actingAs($admin)->get(route('bid-admin.employer-applications', ['only' => 'gt-other']))->assertOk()->assertDontSee('Calloway &amp; Finch LLP', false)->assertSee('Other District Org');
        $this->actingAs($admin)->get(route('bid-admin.employer-applications.show', $a))->assertOk()->assertSee('jordan.ellis@calloway.example');
    }

    public function test_a_district_with_no_bid_row_is_the_platform_admins_only(): void
    {
        $noBid = $this->realDistrict(withBid: false, slug: 'gt-nobid');
        [$application] = $this->submitEmployerApplication($noBid);
        $admin = $this->bidAdminOf($noBid);

        $this->actingAs($admin)->get(route('bid-admin.employer-applications'))->assertOk()->assertSee('no BID partner yet')->assertDontSee('Calloway');
        $this->actingAs($admin)->get(route('bid-admin.employer-applications.show', $application))->assertNotFound();
        $this->actingAs($admin)->post(route('bid-admin.employer-applications.approve', $application), $this->approvePost($application))->assertNotFound();
        $this->assertSame(EmployerApplication::APPLIED, $application->fresh()->status);

        $this->actingAs($this->platformAdmin())->post(route('bid-admin.employer-applications.approve', $application), $this->approvePost($application))->assertRedirect();
        $employer = Employer::where('name', 'Calloway & Finch LLP')->sole();
        $this->assertNull($employer->district->bid, 'No BID row, so the employer has no BID');
        $this->assertSame($noBid->id, $employer->district_id);
        $this->assertFalse($employer->is_demo);
    }

    public function test_approve_and_decline_ask_first_and_need_a_reason_in_their_own_bags(): void
    {
        [$application] = $this->submitEmployerApplication($this->district);
        $admin = $this->bidAdminOf($this->district);

        $this->actingAs($admin)->post(route('bid-admin.employer-applications.approve', $application), ['reason' => 'Looks right.'])
            ->assertOk()->assertSee('Approve Calloway &amp; Finch LLP?', false);
        $this->actingAs($admin)->post(route('bid-admin.employer-applications.decline', $application), ['reason' => 'Not a DC office.'])
            ->assertOk()->assertSee('Decline Calloway &amp; Finch LLP?', false);
        $this->actingAs($admin)->post(route('bid-admin.employer-applications.approve', $application), ['reason' => 'ok', 'confirmed' => Confirmations::APPROVE_EMPLOYER_APPLICATION])
            ->assertSessionHasErrors('reason', null, 'approve');
        $this->actingAs($admin)->post(route('bid-admin.employer-applications.decline', $application), ['reason' => '', 'confirmed' => Confirmations::DECLINE_EMPLOYER_APPLICATION])
            ->assertSessionHasErrors('reason', null, 'decline');
        $this->assertSame(EmployerApplication::APPLIED, $application->fresh()->status);
        $this->assertSame(0, Invitation::count());

        $this->actingAs($admin)->get(route('bid-admin.employer-applications.show', $application))->assertOk()
            ->assertSee('data-confirm="'.Confirmations::approveEmployerApplication($application)->dialogId().'"', false);
    }

    public function test_the_approval_shows_the_invite_link_once(): void
    {
        [$application] = $this->submitEmployerApplication($this->district);
        $admin = $this->bidAdminOf($this->district);

        $response = $this->actingAs($admin)->post(route('bid-admin.employer-applications.approve', $application), $this->approvePost($application));
        $response->assertSessionHas('new_invitation_link');
        $made = session('new_invitation_link');
        $this->assertSame('jordan.ellis@calloway.example', $made['email']);
        $this->assertMatchesRegularExpression('~/invite#\d+\.[A-Za-z0-9]{48}$~', $made['url']);
        $this->followRedirects($response)->assertSee($made['url'], false);
        $this->actingAs($admin)->get(route('bid-admin.employer-applications.show', $application))->assertDontSee($made['url'], false);
    }

    public function test_only_the_platform_admin_opens_a_real_district_and_it_is_logged(): void
    {
        $closed = $this->realDistrict(open: false, slug: 'gt-closed');
        $admin = $this->platformAdmin();

        $this->actingAs($this->bidAdminOf($closed))->post(route('bid-admin.employer-signup', $closed), ['open' => 1, 'reason' => 'Pilot agreed.'])->assertNotFound();
        $this->assertNull($closed->fresh()->employer_signup_opened_at);

        $this->actingAs($admin)->post(route('bid-admin.employer-signup', $closed), ['open' => 1, 'reason' => 'x'])->assertSessionHasErrors('reason', null, 'signup');
        $this->actingAs($admin)->post(route('bid-admin.employer-signup', $closed), ['open' => 1, 'reason' => 'The BID agreed to a pilot.'])->assertSessionHas('status');
        $this->assertNotNull($closed->fresh()->employer_signup_opened_at);
        $this->actingAs($admin)->post(route('bid-admin.employer-signup', $closed), ['open' => 0, 'reason' => 'Pilot paused.'])->assertSessionHas('status');
        $this->assertNull($closed->fresh()->employer_signup_opened_at);
        $this->assertSame([DistrictSignupChange::OPENED, DistrictSignupChange::CLOSED], DistrictSignupChange::where('district_id', $closed->id)->orderBy('id')->pluck('action')->all());

        $demo = District::default();
        $this->actingAs($admin)->post(route('bid-admin.employer-signup', $demo), ['open' => 1, 'reason' => 'Try the demo.'])->assertSessionHas('error', DistrictSignupSettings::DEMO_DISTRICT);
        $this->assertNull($demo->fresh()->employer_signup_opened_at);
    }
}
