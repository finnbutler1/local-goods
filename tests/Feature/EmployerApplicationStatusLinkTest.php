<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Controllers\Employers\ApplyController;
use App\Http\Controllers\InvitationAcceptController;
use App\Models\EmployerApplication;
use App\Models\Invitation;
use App\Models\User;
use App\Services\Employers\EmployerApplications;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesEmployerApplications;
use Tests\TestCase;

/**
 * The applicant's status link (ADR 0047 step 8): only its hash is stored,
 * every kind of miss gets the same answer, and once approved "Set up your
 * sign-in" hands a fresh HR admin invite to the accept flow through the
 * session, never in a URL. That makes the account, signs it in to the new
 * employer and the application becomes active.
 */
class EmployerApplicationStatusLinkTest extends TestCase
{
    use FakesDcAddresses;
    use MakesEmployerApplications;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['employer_signup.enabled' => true]);
        $this->fakeDcAddresses();
    }

    public function test_the_link_opens_the_status_page_and_every_miss_gets_the_same_answer(): void
    {
        [$application, $token] = $this->submitEmployerApplication($this->realDistrict());
        $link = EmployerApplications::statusLink($application, $token);
        $this->assertStringContainsString('/employers/apply/status#', $link);
        $this->assertSame(hash('sha256', $token), $application->getRawOriginal('status_token_hash'));

        foreach (["{$application->id}.".str_repeat('a', 40), ($application->id + 1).".{$token}", 'nonsense', "{$application->id}.{$token}x"] as $bad) {
            $this->post(route('employers.apply.status.open'), ['link' => $bad])->assertSessionHasErrors(['link' => ApplyController::LINK_NOT_VALID]);
        }

        $this->post(route('employers.apply.status.open'), ['link' => $link])->assertRedirect(route('employers.apply.status'));
        $this->get(route('employers.apply.status'))->assertOk()
            ->assertSee('Calloway &amp; Finch LLP', false)->assertSee('Step 2 of 3: waiting for the district to review it.')
            ->assertDontSee('Set up your sign-in')->assertDontSee($token);
    }

    public function test_a_declined_application_shows_the_reason_and_nothing_to_set_up(): void
    {
        $district = $this->realDistrict();
        [$application, $token] = $this->submitEmployerApplication($district);
        app(EmployerApplications::class)->decline($application, $this->bidAdminOf($district), 'Your office is in Virginia.');

        $this->post(route('employers.apply.status.open'), ['link' => "{$application->id}.{$token}"]);
        $this->get(route('employers.apply.status'))->assertOk()->assertSee('Your office is in Virginia.')->assertDontSee('Set up your sign-in');
        $this->post(route('employers.apply.status.sign-in'))->assertRedirect(route('employers.apply.status'))->assertSessionHas('error', EmployerApplications::NOT_APPROVED);
        $this->assertSame(0, Invitation::count());
    }

    public function test_set_up_your_sign_in_makes_the_hr_admin_and_the_application_active(): void
    {
        $district = $this->realDistrict();
        [$application, $token] = $this->submitEmployerApplication($district);
        $made = app(EmployerApplications::class)->approve($application, $this->bidAdminOf($district), 'Office checked.');
        $reviewerCopy = $made['invitation'];

        $this->post(route('employers.apply.status.open'), ['link' => "{$application->id}.{$token}"]);
        $this->get(route('employers.apply.status'))->assertOk()->assertSee('Set up your sign-in');

        $response = $this->post(route('employers.apply.status.sign-in'));
        $response->assertRedirect(route('invite.show'));
        $this->assertStringNotContainsString('#', (string) $response->headers->get('Location'));
        $held = session(InvitationAcceptController::SESSION_KEY);
        $this->assertIsArray($held);
        $this->assertNull($reviewerCopy->fresh()->token_hash, 'The link shown to the reviewer stops working');
        $this->assertNotNull($reviewerCopy->fresh()->revoked_at);
        $fresh = Invitation::findOrFail($held['id']);
        $this->assertTrue($fresh->isOpen());
        $this->assertSame($made['invitation']->invited_by_user_id, $fresh->invited_by_user_id, 'The approver stays the inviter');
        $this->assertSame($fresh->id, $application->fresh()->invitation_id);

        $this->get(route('invite.show'))->assertOk();
        $this->post(route('invite.accept'), ['name' => 'Jordan Ellis', 'email' => 'jordan.ellis@calloway.example', 'password' => 'a-long-test-password-1', 'password_confirmation' => 'a-long-test-password-1'])
            ->assertRedirect(route('employer.dashboard'));

        $user = User::where('email', 'jordan.ellis@calloway.example')->sole();
        $this->assertSame(Auth::id(), $user->id);
        $this->assertSame(Role::EmployerAdmin, $user->actingRole());
        $this->assertSame(EmployerApplication::ACTIVE, $application->fresh()->status);

        $this->actingAs($user);   // with two-step set up (ADR 0056)
        $this->post(route('employers.apply.status.sign-in'))->assertSessionHas('error', EmployerApplications::ALREADY_SET_UP);
    }
}
