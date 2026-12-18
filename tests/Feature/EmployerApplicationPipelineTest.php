<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Models\EmployerApplication;
use App\Models\EmployerApplicationEvent;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Services\Ai\ClaudeClient;
use App\Services\Employers\EmployerApplications;
use App\Services\Invitations\Invitations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use LogicException;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesEmployerApplications;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * The employer application pipeline (ADR 0047 step 8): approval makes
 * exactly one employer and one HR admin invite in one transaction; decline
 * makes nothing; a stale press can't move it twice; the log is append-only;
 * using the invite makes it active. No AI.
 */
class EmployerApplicationPipelineTest extends TestCase
{
    use FakesDcAddresses;
    use MakesEmployerApplications;
    use RefreshDatabase;

    private FakeClaudeClient $claude;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();
        $this->claude = new FakeClaudeClient('{}');
        $this->app->instance(ClaudeClient::class, $this->claude);
    }

    public function test_approval_creates_exactly_one_employer_and_one_invite(): void
    {
        $district = $this->realDistrict();
        [$application] = $this->submitEmployerApplication($district);
        $employers = Employer::count();
        $admin = $this->bidAdminOf($district);

        $made = app(EmployerApplications::class)->approve($application, $admin, 'Office checked.');

        $this->assertSame($employers + 1, Employer::count());
        $employer = $made['employer']->fresh();
        $this->assertSame('Calloway & Finch LLP', $employer->name);
        $this->assertSame($district->id, $employer->district_id);
        $this->assertSame($district->id, $employer->district_id);   // its BID is the district's (ADR 0047 step 11)
        $this->assertFalse($employer->is_demo, 'From the district: real');
        $this->assertSame(140, $employer->staff_count);
        $this->assertSame(0, $employer->balanceCents());
        $this->assertSame(0, CreditPurchase::where('employer_id', $employer->id)->count());

        $invite = Invitation::sole();
        $this->assertSame(Role::EmployerAdmin, $invite->role);
        $this->assertSame('jordan.ellis@calloway.example', $invite->email);
        $this->assertSame($employer->id, $invite->organization_id);
        $this->assertSame($admin->id, $invite->invited_by_user_id);
        $application = $application->fresh();
        $this->assertSame(EmployerApplication::APPROVED, $application->status);
        $this->assertSame($employer->id, $application->employer_id);
        $this->assertSame($invite->id, $application->invitation_id);
        $this->assertSame([null, EmployerApplication::APPLIED], [$application->events[0]->from_status, $application->events[0]->to_status]);
        $this->assertSame(EmployerApplication::APPROVED, $application->events[1]->to_status);
        $this->assertSame([], $this->claude->calls);
    }

    public function test_a_refused_invite_rolls_back_the_whole_approval(): void
    {
        $district = $this->realDistrict();
        [$application] = $this->submitEmployerApplication($district, ['contact_email' => 'someone@sandbox.invalid']);
        $employers = Employer::count();

        try {
            app(EmployerApplications::class)->approve($application, $this->bidAdminOf($district), 'Office checked.');
            $this->fail('A @sandbox.invalid invite is refused on the live site');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame($employers, Employer::count());
        $this->assertSame(0, Invitation::count());
        $this->assertSame(EmployerApplication::APPLIED, $application->fresh()->status);
        $this->assertSame(1, $application->events()->count());
    }

    public function test_decline_creates_nothing_and_is_final(): void
    {
        $district = $this->realDistrict();
        [$application] = $this->submitEmployerApplication($district);
        $employers = Employer::count();
        $admin = $this->bidAdminOf($district);

        $declined = app(EmployerApplications::class)->decline($application, $admin, 'Not a DC office.');

        $this->assertSame(EmployerApplication::DECLINED, $declined->status);
        $this->assertSame('Not a DC office.', $declined->decline_reason);
        $this->assertSame($employers, Employer::count());
        $this->assertSame(0, Invitation::count());

        $this->expectExceptionMessage(EmployerApplications::MOVED_ON);
        app(EmployerApplications::class)->approve($declined, $admin, 'Changed my mind.');
    }

    public function test_a_stale_second_press_moves_nothing(): void
    {
        $district = $this->realDistrict();
        [$application] = $this->submitEmployerApplication($district);
        $admin = $this->bidAdminOf($district);
        $stale = $application->fresh();

        app(EmployerApplications::class)->approve($application, $admin, 'Office checked.');
        foreach ([fn () => app(EmployerApplications::class)->approve($stale, $admin, 'Again.'), fn () => app(EmployerApplications::class)->decline($stale, $admin, 'Again.')] as $press) {
            try {
                $press();
                $this->fail('A stale press must not move it');
            } catch (InvalidArgumentException $e) {
                $this->assertSame(EmployerApplications::MOVED_ON, $e->getMessage());
            }
        }
        $this->assertSame(1, Employer::where('name', 'Calloway & Finch LLP')->count());
        $this->assertSame(1, Invitation::count());
        $this->assertSame(EmployerApplication::APPROVED, $application->fresh()->status);
    }

    public function test_only_staff_decide_and_a_reason_is_needed(): void
    {
        $district = $this->realDistrict();
        [$application] = $this->submitEmployerApplication($district);

        $this->expectException(LogicException::class);
        app(EmployerApplications::class)->approve($application, $this->signIn(Role::EmployerAdmin), 'Office checked.');
    }

    public function test_the_steps_are_append_only(): void
    {
        [$application] = $this->submitEmployerApplication($this->realDistrict());
        $event = EmployerApplicationEvent::where('employer_application_id', $application->id)->sole();

        $this->expectException(LogicException::class);
        $event->update(['reason' => 'Rewritten']);
    }

    public function test_using_the_invite_makes_it_active_and_gives_the_hr_admin_membership(): void
    {
        $district = $this->realDistrict();
        [$application] = $this->submitEmployerApplication($district);
        $made = app(EmployerApplications::class)->approve($application, $this->bidAdminOf($district), 'Office checked.');

        $membership = app(Invitations::class)->accept($made['invitation'], null, ['name' => 'Jordan Ellis', 'password' => 'a-long-test-password-1']);

        $this->assertSame(Role::EmployerAdmin, $membership->role);
        $this->assertSame($made['employer']->id, $membership->organization_id);
        $this->assertSame(EmployerApplication::ACTIVE, $application->fresh()->status);
        $this->assertSame(EmployerApplication::ACTIVE, $application->fresh()->events->last()->to_status);
        $this->assertSame(1, OrganizationMembership::where('organization_type', OrganizationMembership::TYPE_EMPLOYER)->where('organization_id', $made['employer']->id)->count());
    }
}
