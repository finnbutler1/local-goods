<?php

namespace Tests\Feature;

use App\Enums\EmailCategory;
use App\Enums\Role;
use App\Mail\EmployerTermsChangedEmail;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Email\EmailOptOuts;
use App\Services\Employers\EmployerTerms;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\MakesEmployerApplications;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/**
 * employer-terms:notify (ADR 0047 step 10): after the terms version is
 * bumped, HR admins of employers that accepted an older version get one
 * email each. Dry run by default; running it twice sends nothing new.
 */
class EmployerTermsNotifyTest extends TestCase
{
    use MakesEmployerApplications, RefreshDatabase, SendsEmail;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $district = $this->realDistrict();
        $employer = Employer::create(['district_id' => $district->id, 'bid_id' => $district->bid?->id, 'name' => 'Calloway & Finch LLP', 'monthly_allowance_cents' => 0, 'staff_count' => 10]);
        $this->hr = User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create(['email' => 'hr.lead@calloway.example']);
        OrganizationMembership::ensure($this->hr, Role::EmployerAdmin, $employer);
        app(EmployerTerms::class)->accept($employer, $this->hr, 'Jordan Ellis', 'HR Director');
        config(['employer_signup.terms_version' => '2027-02-01']);   // the terms changed
    }

    public function test_dry_run_counts_and_sends_nothing(): void
    {
        $this->emailOn();
        $this->artisan('employer-terms:notify')->expectsOutputToContain('would email 1 HR admin(s)')->assertSuccessful();
        Mail::assertNothingSent();
    }

    public function test_apply_sends_once_and_again_sends_nothing(): void
    {
        $this->emailOn();
        $this->artisan('employer-terms:notify', ['--apply' => true])->assertSuccessful();
        $this->artisan('employer-terms:notify', ['--apply' => true])->expectsOutputToContain('nobody to email')->assertSuccessful();

        Mail::assertSent(EmployerTermsChangedEmail::class, fn ($m) => $m->hasTo('hr.lead@calloway.example') && $m->unsubscribeUrl !== null && $m->termsDate === 'February 1, 2027');
        Mail::assertSentCount(1);
    }

    public function test_opted_out_hr_admins_are_skipped(): void
    {
        $this->emailOn();
        EmailOptOuts::stop('hr.lead@calloway.example', EmailCategory::TermsUpdates);
        $this->artisan('employer-terms:notify', ['--apply' => true])->expectsOutputToContain('turned off by the person')->assertSuccessful();
        Mail::assertNothingSent();
    }

    public function test_apply_refuses_while_email_is_off(): void
    {
        $this->emailOff();
        $this->artisan('employer-terms:notify', ['--apply' => true])->assertFailed();
        Mail::assertNothingSent();
    }
}
