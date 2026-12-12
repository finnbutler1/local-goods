<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Models\EmployerApplication;
use App\Models\EmployerTermsAcceptance;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\Employers\EmployerApplications;
use App\Services\Employers\EmployerTerms;
use App\Services\Sandbox\Sandbox;
use App\Services\Sandbox\SandboxRoutes;
use App\Support\Confirmations;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\UsesFakeStripe;
use Tests\Concerns\UsesSandboxes;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * "A new employer joins" in a sandbox (ADR 0047 step 8), with the public
 * form switched off: sign up into the sandbox's demo district, approve as
 * that district's BID admin, set up the HR admin sign-in in the same
 * browser, pass the terms gate, buy credits. All of it in the sandbox
 * file: no live write, no AI.
 */
class SandboxEmployerSignupTest extends TestCase
{
    use FakesDcAddresses, RefreshDatabase, UsesFakeStripe, UsesSandboxes;

    /** @var list<string> */
    private array $mainWrites = [];

    private FakeClaudeClient $claude;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandboxes();
        $this->fakeStripe();
        $this->fakeDcAddresses();
        $this->claude = new FakeClaudeClient('{}');
        $this->app->instance(ClaudeClient::class, $this->claude);
        $this->assertFalse(config('employer_signup.enabled'), 'The public form is off');
    }

    private function organization(array $overrides = []): array
    {
        return ['organization_name' => 'Calloway & Finch LLP', 'office_address' => '1700 K St NW', 'headcount' => '140',
            'contact_name' => 'Jordan Ellis', 'contact_title' => 'HR Director', 'prototype' => '1', 'authority' => '1', ...$overrides];
    }

    public function test_sign_up_approve_set_up_the_sign_in_accept_the_terms_and_buy(): void
    {
        $this->seed();
        $liveEmployers = Employer::count();
        $main = DB::getDefaultConnection();
        DB::listen(function (QueryExecuted $q) {
            if ($q->connectionName !== Sandbox::CONNECTION && ! preg_match('/^\s*select\b/i', $q->sql) && ! str_contains($q->sql, 'cache')) {
                $this->mainWrites[] = $q->sql;
            }
        });
        $this->startSandbox();

        // The checklist step opens Employer Applications as the BID admin, with the sandbox's own button.
        $this->sandboxPost(route('sandbox.role'), ['role' => 'bid_admin', 'step' => SandboxRoutes::EMPLOYER_JOIN_STEP])
            ->assertRedirect(route('bid-admin.employer-applications'));
        $this->sandboxGet(route('bid-admin.employer-applications'))->assertOk()
            ->assertSee('data-sandbox-employer-apply', false)->assertSee('href="'.route('sandbox.employers.apply').'"', false);
        $this->sandboxGet('/employers/apply')->assertNotFound();

        // Sign up: no email asked; a made-up @sandbox.invalid one; the sandbox's demo district.
        $this->sandboxGet(route('sandbox.employers.apply'))->assertOk()->assertSee('Sign Up as a New Employer')->assertDontSee('Work email');
        $this->sandboxPost(route('sandbox.employers.apply.store'), $this->organization())->assertRedirect(route('sandbox.employers.apply'));
        $application = $this->insideSandbox(fn () => EmployerApplication::sole());
        $this->assertStringEndsWith('@sandbox.invalid', $application->contact_email);
        $this->assertSame(EmployerApplication::APPLIED, $application->status);
        $this->assertTrue($this->insideSandbox(fn () => $application->district->is_demo));
        $this->sandboxGet(route('sandbox.employers.apply'))->assertOk()->assertSee('Go as BID admin: Employer Applications');

        // Approve as the district's BID admin.
        $this->sandboxPost(route('bid-admin.employer-applications.approve', $application->id), ['reason' => 'Office checked.', 'confirmed' => Confirmations::APPROVE_EMPLOYER_APPLICATION])
            ->assertRedirect()->assertSessionHas('new_invitation_link');
        $employer = $this->insideSandbox(fn () => Employer::where('name', 'Calloway & Finch LLP')->sole());
        $this->assertTrue($employer->is_demo);

        // Set up the sign-in in this browser: the sandbox asks a name only and signs in as the new HR admin.
        $this->sandboxGet(route('sandbox.employers.apply'))->assertOk()->assertSee('Set up your sign-in');
        $this->sandboxPost(route('sandbox.employers.sign-in'))->assertRedirect(route('invite.show'));
        $this->sandboxPost(route('invite.accept'), ['name' => 'Jordan Ellis'])->assertRedirect(route('employer.dashboard'));
        $hr = $this->insideSandbox(fn () => User::where('email', $application->contact_email)->sole());
        $this->assertSame(EmployerApplication::ACTIVE, $this->insideSandbox(fn () => $application->fresh()->status));

        // The terms gate: read-only until accepted, then buying works.
        $this->sandboxGet(route('employer.dashboard'))->assertOk()->assertSee('Accept the employer terms')->assertSee('Calloway &amp; Finch LLP', false);
        $this->sandboxPost(route('employer.purchases.store'), ['purchase_amount' => '100'])->assertRedirect(route('employer.dashboard').'#terms');
        $this->assertSame(0, $this->insideSandbox(fn () => CreditPurchase::where('employer_id', $employer->id)->count()));
        $this->sandboxPost(route('employer.terms.accept'), ['full_name' => 'Jordan Ellis', 'job_title' => 'HR Director', 'authority' => '1'])
            ->assertRedirect(route('employer.dashboard'))->assertSessionHas('status', EmployerTerms::ACCEPTED);
        $this->assertSame($hr->id, $this->insideSandbox(fn () => EmployerTermsAcceptance::sole()->accepted_by_user_id));
        $this->sandboxPost(route('employer.purchases.store'), ['purchase_amount' => '100'])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->insideSandbox(fn () => CreditPurchase::where('employer_id', $employer->id)->count()));
        $this->assertSame(10000, $this->insideSandbox(fn () => $employer->fresh()->balanceCents()));

        $this->assertSame($liveEmployers, Employer::count(), 'Nothing reached the live database');
        $this->assertSame(0, EmployerApplication::count());
        $this->assertSame([], $this->mainWrites);
        $this->assertSame([], $this->claude->calls);
    }

    public function test_in_the_second_district_it_joins_that_district(): void
    {
        $this->seed();
        $this->startSandbox();
        $this->switchRole('bid_admin');
        $this->sandboxPost(route('sandbox.district'), ['district' => 'larkspur-row', 'role' => 'bid_admin']);

        // Larkspur Row is a rectangle around 14th and M St NW: the Golden Triangle's 1700 K St NW is outside it.
        $this->sandboxPost(route('sandbox.employers.apply.store'), $this->organization())->assertSessionHasErrors(['office_address' => EmployerApplications::OUTSIDE]);
        $this->assertSame(0, $this->insideSandbox(fn () => EmployerApplication::count()));
    }

    public function test_the_routes_404_outside_a_sandbox(): void
    {
        $this->seed();
        $this->actingAs($this->signIn(Role::BidAdmin))->get('/sandbox/employers/apply')->assertNotFound();
    }
}
