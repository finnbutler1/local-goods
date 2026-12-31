<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Enums\Role;
use App\Http\Middleware\EnsureEmployerTermsAccepted;
use App\Models\Correction;
use App\Models\CreditAllocation;
use App\Models\CreditPurchase;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\EmployerTermsAcceptance;
use App\Models\Invitation;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\Employers\EmployerApplications;
use App\Services\Employers\EmployerTerms;
use App\Services\Invitations\Invitations;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesEmployerApplications;
use Tests\TestCase;

/**
 * The employer terms gate (ADR 0047 step 8). A signed-up (or any real)
 * employer can look around but not buy, give, invite or raise its program
 * until an HR admin accepts the current terms. Anything that stops, lowers
 * or exits always works. Seeded demo employers aren't asked. A new terms
 * version shuts the gate again until someone accepts it.
 */
class EmployerTermsGateTest extends TestCase
{
    use FakesDcAddresses;
    use MakesEmployerApplications;
    use RefreshDatabase;

    /** Routes that add to the program: refused until the terms are accepted. */
    private const GATED = [
        'employer.purchases.store', 'employer.purchases.pay', 'employer.purchases.checkout', 'employer.purchases.sandbox-return',
        'employer.allocations.store', 'employer.monthly.store', 'building.give.preview', 'building.give.store', 'employer.invitations.store', 'employer.invitations.renew', 'employer.roster.store', 'employer.upload.check', 'building.upload.check', 'employer.upload.store', 'employer.upload.invites', 'employer.roster.update', 'employer.roster.back', 'employer.groups.store', 'employer.groups.update', 'employer.groups.move', 'employer.groups.restore',
    ];

    /** Routes that stop, lower or exit, or accept the terms: never gated. */
    private const ALWAYS = [
        'employer.payroll-tax.corrections.store', 'employer.payroll-tax.corrections.cancel', 'employer.payroll-tax.rates', 'employer.payroll-tax.number.update',   // what already happened, for payroll
        'employer.purchases.cancel', 'employer.invitations.revoke', 'employer.roster.destroy', 'employer.roster.left', 'employer.groups.archive', 'employer.sign-in-moves.confirm', 'employer.sign-in-moves.refuse', 'employer.memberships.revoke',
        'employer.correction.store', 'employer.terms.accept',
        'building.amounts.update',   // an amount gives nobody anything: giving is gated
    ];

    /** Checked in its controller: lowering or pausing is allowed, raising or starting isn't. */
    private const IN_CONTROLLER = ['employer.program.update'];

    private Employer $employer;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->fakeDcAddresses();

        $district = $this->realDistrict();
        [$application] = $this->submitEmployerApplication($district);
        $made = app(EmployerApplications::class)->approve($application, $this->bidAdminOf($district), 'Office checked.');
        app(Invitations::class)->accept($made['invitation'], null, ['name' => 'Jordan Ellis', 'password' => 'a-long-test-password-1']);
        $this->employer = $made['employer']->fresh();
        $this->hr = User::where('email', 'jordan.ellis@calloway.example')->sole();
    }

    public function test_every_employer_write_route_is_classified_and_only_the_gated_ones_carry_the_gate(): void
    {
        $writes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $r) => str_starts_with((string) $r->getName(), 'employer.') || str_starts_with((string) $r->getName(), 'building.'))
            ->filter(fn (RoutingRoute $r) => array_diff($r->methods(), ['GET', 'HEAD']) !== [] || $r->getName() === 'employer.purchases.sandbox-return')
            ->mapWithKeys(fn (RoutingRoute $r) => [$r->getName() => in_array(EnsureEmployerTermsAccepted::class, $r->gatherMiddleware(), true)]);

        $this->assertEqualsCanonicalizing([...self::GATED, ...self::ALWAYS, ...self::IN_CONTROLLER], $writes->keys()->all(),
            'A new employer write route must be classified: gated, always allowed or checked in its controller.');
        foreach ($writes as $name => $gated) {
            $this->assertSame(in_array($name, self::GATED, true), $gated, "{$name}");
        }
    }

    public function test_a_new_employer_must_accept_and_seeded_demo_employers_are_not_asked(): void
    {
        $this->assertTrue(EmployerTerms::required($this->employer));
        $this->assertTrue(EmployerTerms::pending($this->employer));
        $meridian = Employer::orderBy('id')->firstOrFail();
        $this->assertTrue($meridian->is_demo);
        $this->assertFalse(EmployerTerms::required($meridian));
        $this->assertTrue(EmployerTerms::accepted($meridian));
        $this->assertSame(0, EmployerTermsAcceptance::count(), 'No backfilled acceptance for the demo');
    }

    /** The version of 2026-12-30 (groups, leaving, taxes and what isn't decided; ADR 0061) closes the gate on the ones before. */
    public function test_an_employer_that_accepted_the_december_12_terms_accepts_again(): void
    {
        EmployerTermsAcceptance::create(['employer_id' => $this->employer->id, 'terms_version' => '2026-12-12', 'accepted_by_user_id' => $this->hr->id,
            'accepted_by_name' => 'Jordan Ellis', 'accepted_by_title' => 'HR Director', 'accepted_at' => now()]);
        $this->actingAs($this->hr)->get(route('employer.dashboard'))->assertOk()->assertSee('The employer terms changed on December 30, 2026');
        $this->actingAs($this->hr)->post(route('employer.purchases.store'), ['purchase_amount' => '100'])->assertSessionHas('error');

        $this->acceptAsHr();
        $this->actingAs($this->hr)->post(route('employer.purchases.store'), ['purchase_amount' => '100'])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame(1, CreditPurchase::where('employer_id', $this->employer->id)->count());
    }

    /** The shared demo login of the live site, through the real pages: nothing to accept, and buying and giving work. */
    public function test_the_shared_demo_employer_buys_and_gives_without_accepting(): void
    {
        config(['demo.accounts.employer_admin.password' => 'fake-demo-password-1']);
        $this->artisan('demo:seed-accounts');
        $demo = User::where('email', config('demo.accounts.employer_admin.email'))->sole();
        $meridian = Employer::where('is_demo', true)->orderBy('id')->firstOrFail();
        $employee = $meridian->employees()->orderBy('id')->firstOrFail();
        $before = $employee->balanceCents();

        $this->actingAs($demo)->get(route('employer.dashboard'))->assertOk()->assertDontSee('Accept the employer terms')->assertDontSee('The employer terms changed');
        $this->actingAs($demo)->get(route('employer.reports'))->assertOk();
        $bought = CreditPurchase::where('employer_id', $meridian->id)->count();
        $this->post(route('employer.purchases.store'), ['purchase_amount' => '100'])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame($bought + 1, CreditPurchase::where('employer_id', $meridian->id)->count());
        $this->post(route('employer.allocations.store'), ['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => 'recognition', 'amount' => '10', 'employee_id' => $employee->id])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame($before + 1000, $employee->fresh()->balanceCents());
        $this->assertSame(0, EmployerTermsAcceptance::where('employer_id', $meridian->id)->count());
    }

    public function test_the_dashboard_opens_read_only_with_the_terms_step(): void
    {
        $this->actingAs($this->hr)->get(route('employer.dashboard'))->assertOk()
            ->assertSee('Accept the employer terms')
            ->assertSee(EmployerTerms::PENDING)
            ->assertSee('Stripe test mode: no real money is charged or paid out.')
            ->assertSee('participation figures', false)
            ->assertSee('Version '.EmployerTerms::version());
        $this->actingAs($this->hr)->get(route('employer.people'))->assertOk()->assertSee(EmployerTerms::PENDING)->assertDontSee('Add someone to the roster');
    }

    public function test_every_gated_route_is_refused_and_changes_nothing(): void
    {
        $roster = Employee::create(['employer_id' => $this->employer->id, 'display_name' => 'Casey Morgan']);
        $purchases = CreditPurchase::count();
        $before = [CreditPurchase::count(), CreditAllocation::count(), Invitation::count(), Employee::where('employer_id', $this->employer->id)->count()];
        $purchase = CreditPurchase::forceCreate(['employer_id' => $this->employer->id, 'amount_cents' => 1000, 'reference' => 'GATE-TEST-1',
            'status' => CreditPurchase::STATUS_PENDING, 'purchased_at' => now()]);
        $invite = Invitation::where('organization_id', $this->employer->id)->orderBy('id')->firstOrFail();

        $posts = [
            route('employer.purchases.store') => ['purchase_amount' => '100'],
            route('employer.purchases.pay', $purchase) => [],
            route('employer.allocations.store') => ['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => Occasion::Monthly->value, 'amount' => '5', 'employee_id' => $roster->id],
            route('employer.invitations.store') => ['role' => 'employee', 'email' => 'casey@calloway.example', 'employee_id' => $roster->id],
            route('employer.invitations.renew', $invite) => ['confirmed' => Confirmations::NEW_INVITATION_LINK],
            route('employer.roster.store') => ['display_name' => 'Riley Quinn'],
            route('employer.roster.update', $roster) => ['display_name' => 'Casey M. Morgan'],
        ];
        foreach ($posts as $uri => $input) {
            $this->actingAs($this->hr)->post($uri, $input)->assertRedirect(route('employer.dashboard').'#terms')->assertSessionHas('error', EmployerTerms::PENDING);
        }
        $this->actingAs($this->hr)->postJson(route('employer.purchases.checkout', $purchase))->assertForbidden()->assertJson(['message' => EmployerTerms::PENDING]);
        $this->actingAs($this->hr)->get(route('employer.purchases.sandbox-return', $purchase))->assertRedirect(route('employer.dashboard').'#terms');

        $this->assertSame($purchases + 1, CreditPurchase::count());
        $this->assertSame(CreditPurchase::STATUS_PENDING, $purchase->fresh()->status);
        $this->assertSame([$before[0] + 1, $before[1], $before[2], $before[3]],
            [CreditPurchase::count(), CreditAllocation::count(), Invitation::count(), Employee::where('employer_id', $this->employer->id)->count()]);
        $this->assertSame('Casey Morgan', $roster->fresh()->display_name);
        $this->assertSame(0, $this->employer->balanceCents());
        $this->assertTrue($invite->fresh()->isOpen() || $invite->fresh()->accepted_at !== null);
    }

    public function test_stopping_and_exiting_still_work_while_the_terms_are_pending(): void
    {
        $roster = Employee::create(['employer_id' => $this->employer->id, 'display_name' => 'Casey Morgan']);
        $purchase = app(CreditLedger::class)->requestPurchase($this->employer, 1000, 'GATE-CANCEL-1');

        $this->actingAs($this->hr)->post(route('employer.purchases.cancel', $purchase), ['confirmed' => Confirmations::CANCEL_PURCHASE])->assertSessionHasNoErrors();
        $this->assertSame(CreditPurchase::STATUS_CANCELLED, $purchase->fresh()->status);
        $this->actingAs($this->hr)->post(route('employer.roster.destroy', $roster), ['confirmed' => Confirmations::REMOVE_ROSTER_ROW]);
        $this->assertNull(Employee::find($roster->id));
    }

    public function test_a_refund_request_works_while_a_new_terms_version_waits(): void
    {
        $this->acceptAsHr();
        app(CreditLedger::class)->purchase($this->employer, 5000, 'GATE-PAID-1');
        config(['employer_signup.terms_version' => '2027-03-01']);
        $this->assertTrue(EmployerTerms::pending($this->employer->fresh()));

        $this->actingAs($this->hr)->post(route('employer.correction.store'), ['reason' => 'bought_too_much'])->assertSessionHas('status');
        $this->assertSame(1, Correction::where('employer_id', $this->employer->id)->where('type', Correction::TYPE_EMPLOYER_REFUND)->count());
    }

    public function test_the_program_can_be_lowered_or_paused_but_not_raised_or_started_while_pending(): void
    {
        Employer::whereKey($this->employer->id)->update(['monthly_allowance_cents' => 10000, 'monthly_budget_cents' => 500000, 'birthday_cents' => 2500, 'welcome_cents' => null]);
        $program = fn (array $o = []) => array_replace_recursive([
            'monthly_allowance' => '100', 'monthly_budget' => '5000',
            'occasions' => ['birthday' => ['enabled' => '1', 'amount' => '25'], 'welcome' => ['enabled' => '0', 'amount' => ''], 'recognition' => ['enabled' => '0', 'amount' => '']],
        ], $o);
        $saved = fn () => $this->employer->fresh()->only(['monthly_allowance_cents', 'monthly_budget_cents', 'birthday_cents', 'welcome_cents']);

        // Lowering, switching off and lowering the cap: saved.
        foreach ([
            [['monthly_allowance' => '80'], ['monthly_allowance_cents' => 8000]],
            [['occasions' => ['birthday' => ['amount' => '20']]], ['birthday_cents' => 2000]],
            [['monthly_budget' => '3000'], ['monthly_budget_cents' => 300000]],
        ] as [$change, $expect]) {
            Employer::whereKey($this->employer->id)->update(['monthly_allowance_cents' => 10000, 'monthly_budget_cents' => 500000, 'birthday_cents' => 2500]);
            $this->actingAs($this->hr)->post(route('employer.program.update'), $program($change))->assertRedirect(route('employer.dashboard').'#program');
            foreach ($expect as $column => $value) {
                $this->assertSame($value, $this->employer->fresh()->{$column}, $column);
            }
        }
        Employer::whereKey($this->employer->id)->update(['monthly_allowance_cents' => 10000, 'monthly_budget_cents' => 500000, 'birthday_cents' => 2500]);
        $this->actingAs($this->hr)->post(route('employer.program.update'), $program(['occasions' => ['birthday' => ['enabled' => '0', 'amount' => '']]]))->assertRedirect(route('employer.dashboard').'#program');
        $this->assertNull($this->employer->fresh()->birthday_cents, 'Switching an occasion off is saved');
        Employer::whereKey($this->employer->id)->update(['monthly_budget_cents' => null, 'birthday_cents' => 2500]);
        $this->actingAs($this->hr)->post(route('employer.program.update'), $program(['monthly_budget' => '4000']))->assertRedirect(route('employer.dashboard').'#program');
        $this->assertSame(400000, $this->employer->fresh()->monthly_budget_cents, 'Adding a cap limits giving: saved');

        // Raising, starting, removing the cap or a mixed change: refused whole.
        Employer::whereKey($this->employer->id)->update(['monthly_allowance_cents' => 10000, 'monthly_budget_cents' => 500000, 'birthday_cents' => 2500, 'welcome_cents' => null]);
        $before = $saved();
        foreach ([
            ['monthly_allowance' => '150'],
            ['occasions' => ['welcome' => ['enabled' => '1', 'amount' => '10']]],
            ['occasions' => ['birthday' => ['amount' => '30']]],
            ['monthly_budget' => '6000'],
            ['monthly_budget' => ''],
            ['monthly_allowance' => '50', 'occasions' => ['birthday' => ['amount' => '40']]],
        ] as $change) {
            $this->actingAs($this->hr)->post(route('employer.program.update'), $program($change))
                ->assertRedirect(route('employer.dashboard').'#terms')->assertSessionHas('error', EmployerTerms::PENDING);
            $this->assertSame($before, $saved(), json_encode($change));
        }

        Employer::whereKey($this->employer->id)->update(['monthly_allowance_cents' => 0]);
        $this->actingAs($this->hr)->post(route('employer.program.update'), $program())->assertRedirect(route('employer.dashboard').'#terms');
        $this->assertSame(0, (int) $this->employer->fresh()->monthly_allowance_cents, 'Setting it from 0 starts the program: refused');

        // After acceptance, raises work.
        $this->acceptAsHr();
        $this->actingAs($this->hr)->post(route('employer.program.update'), $program(['monthly_allowance' => '150']))->assertRedirect(route('employer.dashboard').'#program');
        $this->assertSame(15000, $this->employer->fresh()->monthly_allowance_cents);
    }

    public function test_accepting_stores_the_attestation_and_opens_the_gate(): void
    {
        $this->actingAs($this->hr)->post(route('employer.terms.accept'), ['full_name' => 'Jordan Ellis', 'job_title' => 'HR Director'])
            ->assertSessionHasErrors('authority', null, 'terms');
        $this->assertSame(0, EmployerTermsAcceptance::count());

        $this->actingAs($this->hr)->post(route('employer.terms.accept'), ['full_name' => 'Jordan Ellis', 'job_title' => 'HR Director', 'authority' => '1'])
            ->assertRedirect(route('employer.dashboard'))->assertSessionHas('status', EmployerTerms::ACCEPTED);

        $row = EmployerTermsAcceptance::sole();
        $this->assertSame([$this->employer->id, EmployerTerms::version(), $this->hr->id, 'Jordan Ellis', 'HR Director'],
            [$row->employer_id, $row->terms_version, $row->accepted_by_user_id, $row->accepted_by_name, $row->accepted_by_title]);
        $this->assertNotNull($row->accepted_at);
        $this->assertFalse(EmployerTerms::pending($this->employer));

        $this->actingAs($this->hr)->post(route('employer.purchases.store'), ['purchase_amount' => '100'])->assertSessionHasNoErrors();
        $this->assertSame(1, CreditPurchase::where('employer_id', $this->employer->id)->count());
        $this->actingAs($this->hr)->get(route('employer.dashboard'))->assertOk()->assertSee('accepted by Jordan Ellis, HR Director');
    }

    public function test_only_an_hr_admin_of_the_employer_accepts(): void
    {
        $other = User::factory()->role(Role::EmployerAdmin)->create(['name' => 'Someone Else']);   // Meridian's HR admin

        $this->expectExceptionMessage(EmployerTerms::NOT_HR_ADMIN);
        app(EmployerTerms::class)->accept($this->employer, $other, 'Someone Else', 'Director');
    }

    public function test_a_new_terms_version_shuts_the_gate_until_accepted_again(): void
    {
        $this->acceptAsHr();
        $this->assertFalse(EmployerTerms::pending($this->employer));

        config(['employer_signup.terms_version' => '2027-03-01']);
        $this->assertTrue(EmployerTerms::pending($this->employer));
        $message = sprintf(EmployerTerms::CHANGED, 'March 1, 2027');
        $this->actingAs($this->hr)->post(route('employer.purchases.store'), ['purchase_amount' => '100'])->assertSessionHas('error', $message);
        $this->actingAs($this->hr)->get(route('employer.dashboard'))->assertOk()->assertSee($message);

        $this->acceptAsHr();
        $this->assertFalse(EmployerTerms::pending($this->employer));
        $this->assertSame(['2026-12-30', '2027-03-01'], EmployerTermsAcceptance::orderBy('id')->pluck('terms_version')->all(), 'The earlier acceptance is kept');
    }

    /** Employers accept a version, never a page's "Last updated" date (Finn, 2026-12-31). */
    public function test_a_new_date_on_privacy_or_terms_asks_no_one_to_accept_again(): void
    {
        $this->acceptAsHr();
        config(['localgoods.pages_updated.privacy' => '2027-03-04', 'localgoods.pages_updated.terms' => '2027-03-04']);
        $this->assertFalse(EmployerTerms::pending($this->employer->fresh()));
        $this->assertSame(1, EmployerTermsAcceptance::count());
    }

    public function test_no_purchase_or_fee_row_exists_before_acceptance_even_with_the_fee_on(): void
    {
        config(['payments.employer_platform_fee_enabled' => true]);
        $this->actingAs($this->hr)->post(route('employer.purchases.store'), ['purchase_amount' => '100']);
        $this->assertSame(0, CreditPurchase::where('employer_id', $this->employer->id)->count());
        $this->assertSame(0, $this->employer->ledgerEntries()->count());
    }

    private function acceptAsHr(): void
    {
        app(EmployerTerms::class)->accept($this->employer, $this->hr, 'Jordan Ellis', 'HR Director');
    }
}
