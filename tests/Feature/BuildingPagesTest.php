<?php

namespace Tests\Feature;

use App\Enums\OrganizationKind;
use App\Enums\Role;
use App\Mail\LeftEmployerEmail;
use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\CreditLedger;
use App\Support\RequiredTwoStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesBuildings;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/** A building manager's pages (ADR 0062): their own, the shared ones in a building's words, and nobody else's. */
class BuildingPagesTest extends TestCase
{
    use MakesBuildings, PlacesMerchantsInTheDistrict, RefreshDatabase;

    private const OWN = ['/building', '/building/give', '/building/reports', '/building/all'];

    private const SHARED = ['/building/residents', '/building/residents/upload', '/building/monthly', '/building/billing'];

    private User $manager;

    private Employer $first;

    private Employer $second;

    protected function setUp(): void
    {
        parent::setUp();
        $district = $this->inTheDistrict()['district_id'];
        $this->manager = User::factory()->withoutMembership()->role(Role::EmployerAdmin)->create();
        $this->first = $this->makeBuilding('Example House', $district, 2, $this->manager);
        $this->second = $this->makeBuilding('Sample Court', $district, 2, $this->manager);
        app(CreditLedger::class)->purchase($this->first, 50000, 'TEST-1');
    }

    private function asManagerOf(Employer $building): self
    {
        $this->actingAsWithoutMembership($this->manager);
        $this->post(route('choose.store'), ['membership_id' => OrganizationMembership::where('user_id', $this->manager->id)->where('organization_id', $building->id)->value('id')]);

        return $this;
    }

    public function test_every_page_opens_and_never_says_employee_hr_or_staff(): void
    {
        $this->asManagerOf($this->first);
        foreach ([...self::OWN, ...self::SHARED] as $uri) {
            $html = $this->get($uri)->assertOk()->getContent();
            $this->assertSame([], AccessibilityAudit::problems($html), $uri);
            // The words a manager reads: the main part, without the AI notice, which says what the AI was tested on.
            $main = preg_replace('~<script.*?</script>~s', '', substr($html, (int) strpos($html, '<main'), (int) strpos($html, '</main>') - (int) strpos($html, '<main')));
            $words = str_replace(OrganizationKind::AI_NOTICE, '', html_entity_decode(strip_tags((string) $main), ENT_QUOTES));
            foreach (['employee', 'HR admin', 'HR records', 'staff', 'your team', 'payroll', 'roster', 'their job', 'employer'] as $word) {
                $this->assertStringNotContainsStringIgnoringCase($word, $words, "{$uri} says \"{$word}\"");
            }
        }
        $this->get('/building')->assertSee('Building manager');
    }

    public function test_the_home_shows_what_was_bought_given_and_is_left(): void
    {
        app(CreditLedger::class)->allocate($this->first, $this->first->employees()->firstOrFail(), 12000);
        $this->asManagerOf($this->first)->get('/building')->assertOk()->assertSeeInOrder(['Bought', '$500.00', 'Given to residents', '$120.00', 'Left to give', '$380.00'])
            ->assertSee('Sample Court')->assertSee(OrganizationKind::AI_NOTICE);
    }

    public function test_the_ai_notice_is_on_the_home_and_the_reports(): void
    {
        $this->asManagerOf($this->first);
        foreach (['/building', '/building/reports', '/building/all'] as $uri) {
            $this->get($uri)->assertOk()->assertSee('Never tested on residential payments. Our accuracy figures come from employee-style cases.');
        }
    }

    public function test_an_employers_own_pages_lead_to_the_buildings_or_are_not_there(): void
    {
        $this->asManagerOf($this->first);
        $this->get('/employer?buy=20.00')->assertRedirect(route('building.home', ['buy' => '20.00']));
        $this->get('/employer/reports')->assertRedirect(route('building.reports'));
        // Every page the two share has an address of the building's own: "/employer" is never at the top of one.
        foreach (['people' => 'residents', 'roster/upload' => 'residents/upload', 'monthly' => 'monthly', 'billing' => 'billing'] as $theirs => $ours) {
            $this->get("/employer/{$theirs}")->assertRedirect(url("/building/{$ours}"));
        }
        $purchase = CreditPurchase::firstOrFail();
        $membership = OrganizationMembership::where('user_id', $this->manager->id)->where('organization_id', $this->first->id)->firstOrFail();
        $this->get(route('employer.billing.receipt', $purchase))->assertRedirect(route('building.billing.receipt', $purchase));
        $this->get(route('building.billing.receipt', $purchase))->assertOk();
        $this->get(route('employer.memberships.edit', $membership))->assertRedirect(route('building.residents.access', $membership));
        $this->get('/employer/groups')->assertNotFound();
        $this->get('/employer/payroll.csv')->assertNotFound();
        $this->get('/employer/reports.csv')->assertNotFound();
        foreach (['employer.program.update', 'employer.allocations.store', 'employer.groups.store'] as $route) {
            $this->post(route($route), [])->assertNotFound();
        }
    }

    public function test_a_message_on_its_way_to_the_dashboard_arrives_at_the_building(): void
    {
        $this->asManagerOf($this->first);
        $this->followingRedirects()->post(route('employer.purchases.store'), ['purchase_amount' => '25'])->assertOk()->assertSee('Building Home')->assertSee('$25.00');
    }

    public function test_nobody_else_can_open_a_buildings_pages(): void
    {
        $hr = User::factory()->withoutMembership()->role(Role::EmployerAdmin)->create();
        OrganizationMembership::ensure($hr, Role::EmployerAdmin, Employer::create(['name' => 'Example Employer', 'monthly_allowance_cents' => 1000, ...array_intersect_key($this->inTheDistrict(), ['district_id' => 1])]));
        foreach (self::OWN as $uri) {
            $this->actingAsWithoutMembership($hr)->get($uri)->assertNotFound();
            foreach ([Role::Employee, Role::Merchant, Role::BidAdmin, Role::PlatformAdmin] as $role) {
                $this->assertContains($this->actingAs(User::factory()->role($role)->create())->get($uri)->status(), [302, 403, 404], "{$role->value} opened {$uri}");
            }
        }
    }

    public function test_a_manager_reaches_only_the_buildings_they_manage(): void
    {
        $stranger = $this->makeBuilding('Not Theirs Tower', $this->first->district_id, 2, User::factory()->withoutMembership()->role(Role::EmployerAdmin)->create());
        $this->asManagerOf($this->first);
        foreach (['/building', '/building/all', '/building/all.csv'] as $uri) {
            $response = $this->get($uri)->assertOk();
            $body = str_contains((string) $response->headers->get('Content-Disposition'), 'attachment') ? $response->streamedContent() : $response->getContent();
            $this->assertStringNotContainsString($stranger->name, $body);
            $this->assertStringContainsString($this->second->name, $body);
        }
        $this->post(route('employer.roster.left', $this->second->employees()->firstOrFail()))->assertNotFound();

        // Removed from one of them: it is gone from the combined page at once.
        OrganizationMembership::where('user_id', $this->manager->id)->where('organization_id', $this->second->id)->update(['revoked_at' => now()]);
        $this->get('/building/all')->assertOk()->assertDontSee($this->second->name);
    }

    public function test_the_moved_out_email_has_a_buildings_words(): void
    {
        $email = new LeftEmployerEmail('Example House', true);
        foreach (['mail.left-employer', 'mail.left-employer-text'] as $view) {
            $body = view($view, ['employerName' => $email->employerName, 'building' => $email->building, 'canReset' => $email->canReset, 'links' => false, 'subjectLine' => 'S', 'footerLine' => 'F', 'unsubscribeUrl' => null, 'category' => null])->render();
            $this->assertStringContainsString('Example House told us you moved out.', $body);
            $this->assertStringNotContainsString('work', $body);
        }
    }

    public function test_a_manager_must_have_two_step_sign_in(): void
    {
        $this->assertTrue(app(RequiredTwoStep::class)->appliesTo($this->manager));
    }
}
