<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Employer;
use App\Models\EmployerApplication;
use App\Models\EmployerApplicationEvent;
use App\Services\Ai\ClaudeClient;
use App\Services\Employers\EmployerApplications;
use App\Services\Employers\EmployerTerms;
use App\Support\FormTimingToken;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesEmployerApplications;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * The public employer sign-up form (ADR 0047 step 8), with the switch on:
 * the guards, the address check (anything but inside saves nothing), the
 * status link shown once, and no AI anywhere.
 */
class EmployerApplyFormTest extends TestCase
{
    use FakesDcAddresses;
    use MakesEmployerApplications;
    use RefreshDatabase;

    private FakeClaudeClient $claude;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['employer_signup.enabled' => true]);
        $this->fakeDcAddresses();
        $this->claude = new FakeClaudeClient('{}');
        $this->app->instance(ClaudeClient::class, $this->claude);
    }

    public function test_the_form_lists_only_open_real_districts_and_says_what_the_bid_sees(): void
    {
        $open = $this->realDistrict();
        $closed = $this->realDistrict(open: false, slug: 'gt-closed');

        $this->get(route('employers.apply'))->assertOk()
            ->assertSee($open->name)->assertDontSee($closed->name)
            ->assertDontSee('>'.District::default()->name.'</option>', false)
            ->assertSee("The district's BID can see your organization's participation figures.")
            ->assertSee('I understand this is a prototype in Stripe test mode with no real money')
            ->assertSee('I can act for this organization')
            ->assertSee('Employer terms version '.EmployerTerms::version());
    }

    public function test_with_no_open_district_the_form_says_so(): void
    {
        $this->get(route('employers.apply'))->assertOk()->assertSee('No district is open to employer sign-up right now.');
    }

    public function test_a_good_application_is_saved_once_with_its_attestation_and_a_status_link_shown_once(): void
    {
        $district = $this->realDistrict();

        $response = $this->post(route('employers.apply.store'), $this->employerApplyPost($district))->assertOk()
            ->assertSee("Keep this link: it's how you'll check your application.", false);

        $application = EmployerApplication::sole();
        $this->assertSame(EmployerApplication::APPLIED, $application->status);
        $this->assertSame('Jordan Ellis', $application->contact_name);
        $this->assertSame('HR Director', $application->contact_title);
        $this->assertSame(EmployerTerms::version(), $application->terms_version);
        $this->assertNotNull($application->attested_at);
        $this->assertNotNull($application->prototype_acknowledged_at);
        $this->assertSame(140, $application->headcount);
        $this->assertSame($district->id, $application->district_id);
        $this->assertSame(1, EmployerApplicationEvent::count());
        $this->assertSame(0, Employer::where('name', 'Calloway & Finch LLP')->count(), 'No employer before approval');

        preg_match('~/employers/apply/status#(\d+)\.([A-Za-z0-9]{40})~', $response->getContent(), $m);
        $this->assertNotEmpty($m);
        $this->assertSame(hash('sha256', $m[2]), $application->status_token_hash, 'Only the hash is stored');
        $this->assertStringNotContainsString($m[2], json_encode($application->getAttributes()));
        $this->assertSame([], $this->claude->calls, 'No AI anywhere in employer sign-up');
    }

    public function test_an_address_outside_not_found_or_unchecked_saves_nothing(): void
    {
        $district = $this->realDistrict();

        $this->from(route('employers.apply'))->post(route('employers.apply.store'), $this->employerApplyPost($district, ['office_address' => '50 Massachusetts Ave NE']))
            ->assertRedirect(route('employers.apply'))->assertSessionHasErrors(['office_address' => EmployerApplications::OUTSIDE]);
        $this->from(route('employers.apply'))->post(route('employers.apply.store'), $this->employerApplyPost($district, ['office_address' => '9 Nowhere Lane NW']))
            ->assertSessionHasErrors(['office_address' => EmployerApplications::NOT_FOUND]);
        $this->fakeDcAddresses(down: true);
        $this->from(route('employers.apply'))->post(route('employers.apply.store'), $this->employerApplyPost($district))
            ->assertSessionHasErrors(['office_address' => EmployerApplications::NOT_CHECKED]);

        $this->assertSame(0, EmployerApplication::count());
        $this->assertSame(0, EmployerApplicationEvent::count());
        $this->assertSame([], $this->claude->calls);
    }

    public function test_a_closed_or_demo_district_is_refused(): void
    {
        $closed = $this->realDistrict(open: false);
        $this->post(route('employers.apply.store'), $this->employerApplyPost($closed))->assertSessionHasErrors('district_id');
        $this->post(route('employers.apply.store'), $this->employerApplyPost(District::default()))->assertSessionHasErrors('district_id');
        $this->assertSame(0, EmployerApplication::count());
    }

    public function test_the_honeypot_and_a_too_fast_post_look_sent_and_save_nothing(): void
    {
        $district = $this->realDistrict();

        $this->post(route('employers.apply.store'), $this->employerApplyPost($district, ['website' => 'https://spam.example']))
            ->assertOk()->assertSee('Application sent')->assertDontSee('/employers/apply/status#');
        $this->post(route('employers.apply.store'), [...$this->employerApplyPost($district), FormTimingToken::FIELD => FormTimingToken::make()])
            ->assertOk()->assertSee('Application sent')->assertDontSee('/employers/apply/status#');

        $this->assertSame(0, EmployerApplication::count());
    }

    public function test_a_missing_tampered_or_old_timing_token_is_a_form_error(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $district = $this->realDistrict();
        $post = $this->employerApplyPost($district);

        foreach (['', 'not-a-token', null] as $token) {
            $this->post(route('employers.apply.store'), [...$post, FormTimingToken::FIELD => $token])->assertSessionHasErrors('form');
        }
        $this->travel(-3)->hours();
        $old = FormTimingToken::make();
        $this->travelBack();
        $this->post(route('employers.apply.store'), [...$post, FormTimingToken::FIELD => $old])->assertSessionHasErrors('form');
        $this->assertSame(0, EmployerApplication::count());
    }

    public function test_both_boxes_and_every_field_are_required(): void
    {
        $district = $this->realDistrict();
        $post = $this->employerApplyPost($district);
        unset($post['prototype'], $post['authority'], $post['contact_title']);

        $this->post(route('employers.apply.store'), $post)->assertSessionHasErrors(['prototype', 'authority', 'contact_title']);
        $this->assertSame(0, EmployerApplication::count());
    }

    public function test_three_applications_per_ten_minutes_per_visitor(): void
    {
        $district = $this->realDistrict();

        foreach (range(1, 3) as $i) {
            $this->post(route('employers.apply.store'), $this->employerApplyPost($district, ['contact_email' => "hr{$i}@calloway.example"]))->assertOk();
        }
        $this->post(route('employers.apply.store'), $this->employerApplyPost($district, ['contact_email' => 'hr4@calloway.example']))->assertStatus(429);
        $this->assertSame(3, EmployerApplication::count());
    }
}
