<?php

namespace Tests\Feature;

use App\Models\Employer;
use App\Models\EmployerApplication;
use App\Models\EmployerApplicationEvent;
use App\Models\EmployerTermsAcceptance;
use App\Models\Invitation;
use App\Models\User;
use App\Services\Employers\EmployerApplications;
use App\Services\Employers\EmployerTerms;
use App\Services\Invitations\Invitations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesEmployerApplications;
use Tests\TestCase;

/**
 * employer-applications:purge (ADR 0047 step 8), at each cutoff: declined
 * 12 months after the decision; never decided 12 months after sending;
 * approved with no sign-in 90 days after the invite expired; active kept.
 * The employer and its terms acceptances always stay. Counts only.
 */
class PurgeEmployerApplicationsTest extends TestCase
{
    use FakesDcAddresses;
    use MakesEmployerApplications;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();
        $this->travelTo('2027-01-10 12:00:00');
    }

    private function exists(EmployerApplication $a): bool
    {
        return EmployerApplication::whereKey($a->id)->exists();
    }

    public function test_a_declined_application_goes_12_months_after_the_decision(): void
    {
        $district = $this->realDistrict();
        [$a] = $this->submitEmployerApplication($district);
        $this->travel(1)->months();
        app(EmployerApplications::class)->decline($a, $this->bidAdminOf($district), 'Not a DC office.');
        $decided = now()->copy();

        $this->travelTo($decided->copy()->addMonths(12)->subSecond());
        $this->artisan('employer-applications:purge')->assertSuccessful();
        $this->assertTrue($this->exists($a), 'A second before the cutoff it stays');

        $this->travelTo($decided->copy()->addMonths(12)->addSecond());
        $this->artisan('employer-applications:purge', ['--dry-run' => true])->expectsOutputToContain('Would delete 1 employer application(s) with 2 step(s)')->assertSuccessful();
        $this->assertTrue($this->exists($a), 'A dry run deletes nothing');
        $this->artisan('employer-applications:purge')->expectsOutputToContain('Deleted 1 employer application(s)')->assertSuccessful();
        $this->assertFalse($this->exists($a));
        $this->assertSame(0, EmployerApplicationEvent::where('employer_application_id', $a->id)->count());
    }

    public function test_an_undecided_application_goes_12_months_after_it_was_sent(): void
    {
        [$a] = $this->submitEmployerApplication($this->realDistrict());
        $sent = $a->created_at->copy();

        $this->travelTo($sent->copy()->addMonths(12)->subSecond());
        $this->artisan('employer-applications:purge')->assertSuccessful();
        $this->assertTrue($this->exists($a));
        $this->travelTo($sent->copy()->addMonths(12)->addSecond());
        $this->artisan('employer-applications:purge')->assertSuccessful();
        $this->assertFalse($this->exists($a));
    }

    public function test_an_approved_application_with_no_sign_in_goes_90_days_after_the_invite_expired_and_the_employer_stays(): void
    {
        $district = $this->realDistrict();
        [$a] = $this->submitEmployerApplication($district);
        $made = app(EmployerApplications::class)->approve($a, $this->bidAdminOf($district), 'Office checked.');
        $expires = $made['invitation']->expires_at->copy();

        $this->travelTo($expires->copy()->addDays(90)->subSecond());
        $this->artisan('employer-applications:purge')->assertSuccessful();
        $this->assertTrue($this->exists($a));

        $this->travelTo($expires->copy()->addDays(90)->addSecond());
        $this->artisan('employer-applications:purge')->expectsOutputToContain('1 approved with no sign-in set up 90 days after the invite expired')->assertSuccessful();
        $this->assertFalse($this->exists($a));
        $this->assertTrue(Employer::whereKey($made['employer']->id)->exists(), 'The employer record stays');
    }

    public function test_the_invites_expiry_still_counts_once_invitations_purge_removed_the_invite(): void
    {
        $district = $this->realDistrict();
        [$a] = $this->submitEmployerApplication($district);
        $made = app(EmployerApplications::class)->approve($a, $this->bidAdminOf($district), 'Office checked.');
        $expires = $made['invitation']->expires_at->copy();
        Invitation::whereKey($made['invitation']->id)->delete();
        $this->assertNull($a->fresh()->invitation_id);

        $this->travelTo($expires->copy()->addDays(90)->subMinute());
        $this->artisan('employer-applications:purge')->assertSuccessful();
        $this->assertTrue($this->exists($a));
        $this->travelTo($expires->copy()->addDays(90)->addMinute());
        $this->artisan('employer-applications:purge')->assertSuccessful();
        $this->assertFalse($this->exists($a));
    }

    public function test_an_active_application_and_terms_acceptances_are_kept(): void
    {
        $district = $this->realDistrict();
        [$a] = $this->submitEmployerApplication($district);
        $made = app(EmployerApplications::class)->approve($a, $this->bidAdminOf($district), 'Office checked.');
        app(Invitations::class)->accept($made['invitation'], null, ['name' => 'Jordan Ellis', 'password' => 'a-long-test-password-1']);
        app(EmployerTerms::class)->accept($made['employer'], User::where('email', 'jordan.ellis@calloway.example')->sole(), 'Jordan Ellis', 'HR Director');

        $this->travel(10)->years();
        $this->artisan('employer-applications:purge')->assertSuccessful();
        $this->assertTrue($this->exists($a));
        $this->assertSame(1, EmployerTermsAcceptance::count());
    }
}
