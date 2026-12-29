<?php

namespace Tests\Feature;

use App\Enums\EmailCategory;
use App\Enums\Role;
use App\Mail\EmployerApplicationDeclinedEmail;
use App\Mail\InviteEmail;
use App\Mail\MerchantApplicationDecisionEmail;
use App\Services\Email\EmailOptOuts;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesEmployerApplications;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/**
 * Applicants hear that a decision was made (ADR 0047 step 10; optional):
 * once, after it committed, to the application's contact email, never with
 * the reason or a status token. An employer approval sends the invite
 * instead. Off or opted out: nothing.
 */
class ApplicationDecisionEmailTest extends TestCase
{
    use FakesDcAddresses, MakesApplications, MakesEmployerApplications, RefreshDatabase, SendsEmail;

    private const REASON = 'Independent, inside the district: welcome.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();
        $this->eligibilityReply();
    }

    public function test_approving_a_shop_emails_the_applicant_once_without_the_reason(): void
    {
        $this->emailOn();
        $application = $this->checked(['contact_email' => 'kettle.owner@inbox.test']);

        $this->actingAs($this->signIn(Role::BidAdmin))->post(route('bid-admin.applications.approve', $application), ['reason' => self::REASON, ...$this->checklistFields($application)])
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'We emailed them'));

        Mail::assertSent(MerchantApplicationDecisionEmail::class, function (MerchantApplicationDecisionEmail $m) {
            $html = $m->render();

            return $m->hasTo('kettle.owner@inbox.test') && $m->approved && ! str_contains($html, self::REASON) && str_contains($html, '/apply/status');
        });
        Mail::assertSentCount(1);
    }

    public function test_declining_a_shop_emails_the_decision(): void
    {
        $this->emailOn();
        $application = $this->checked(['contact_email' => 'kettle.owner@inbox.test']);

        $this->actingAs($this->signIn(Role::BidAdmin))->post(route('bid-admin.applications.decline', $application), ['reason' => self::REASON, ...$this->checklistFields($application), 'confirmed' => Confirmations::DECLINE_APPLICATION]);

        Mail::assertSent(MerchantApplicationDecisionEmail::class, fn ($m) => ! $m->approved);
    }

    public function test_a_refused_decision_sends_nothing(): void
    {
        $this->emailOn();
        $application = $this->approved();

        $this->actingAs($this->signIn(Role::BidAdmin))->post(route('bid-admin.applications.approve', $application), ['reason' => self::REASON, ...$this->checklistFields($application)])->assertSessionHas('error');

        Mail::assertNothingSent();
    }

    public function test_opted_out_or_off_sends_nothing(): void
    {
        $this->emailOn();
        EmailOptOuts::stop('kettle.owner@inbox.test', EmailCategory::ApplicationUpdates);
        $application = $this->checked(['contact_email' => 'kettle.owner@inbox.test']);
        $this->actingAs($this->signIn(Role::BidAdmin))->post(route('bid-admin.applications.approve', $application), ['reason' => self::REASON, ...$this->checklistFields($application)]);
        Mail::assertNothingSent();

        $this->emailOff();
        $other = $this->checked(['contact_email' => 'second.owner@inbox.test', 'business_name' => 'Second Shop']);
        $this->actingAs($this->signIn(Role::BidAdmin))->post(route('bid-admin.applications.approve', $other), ['reason' => self::REASON, ...$this->checklistFields($other)])
            ->assertSessionHas('status', fn ($s) => ! str_contains($s, 'We emailed'));
        Mail::assertNothingSent();
    }

    public function test_an_employer_decline_is_emailed_and_an_approval_sends_only_the_invite(): void
    {
        $this->emailOn();
        $district = $this->realDistrict();
        [$declined] = $this->submitEmployerApplication($district);
        [$approved] = $this->submitEmployerApplication($district, ['organization_name' => 'Second Org', 'contact_email' => 'hr@second.example']);
        $admin = $this->bidAdminOf($district);

        $this->actingAs($admin)->post(route('bid-admin.employer-applications.decline', $declined), ['reason' => 'Outside our program for now.', 'confirmed' => Confirmations::DECLINE_EMPLOYER_APPLICATION]);
        $this->actingAs($admin)->post(route('bid-admin.employer-applications.approve', $approved), ['reason' => 'Office checked, welcome aboard.', 'confirmed' => Confirmations::APPROVE_EMPLOYER_APPLICATION]);

        Mail::assertSent(EmployerApplicationDeclinedEmail::class, fn ($m) => $m->hasTo('jordan.ellis@calloway.example') && ! str_contains($m->render(), 'Outside our program'));
        Mail::assertSent(InviteEmail::class, fn ($m) => $m->hasTo('hr@second.example'));
        Mail::assertSentCount(2);
    }
}
