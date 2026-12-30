<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AdminAuditEvent;
use App\Models\Employee;
use App\Models\EmployeeGroup;
use App\Models\Employer;
use App\Models\User;
use App\Services\EmployeeGroups;
use App\Services\EmployeeLeaving;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesInvitations;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * Groups with their own monthly amount (ADR 0061): one per person or none,
 * archived and never deleted, and no money moves by itself.
 * GroupsStayPrivateTest covers what they must never reach.
 */
class EmployeeGroupsTest extends TestCase
{
    use MakesInvitations, RefreshDatabase, SeedsOnAFixedDate;

    private Employer $employer;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->employer = Employer::orderBy('id')->firstOrFail();
        $this->hr = $this->hrAdmin();
    }

    private function add(string $name = 'Interns', string $monthly = '75')
    {
        return $this->post(route('employer.groups.store'), ['group_name' => $name, 'monthly' => $monthly]);
    }

    private function group(string $name = 'Interns'): EmployeeGroup
    {
        return EmployeeGroup::where('name', $name)->sole();
    }

    public function test_hr_adds_changes_fills_empties_archives_and_brings_back(): void
    {
        $lines = DB::table('credit_ledger_entries')->count();
        $this->add()->assertRedirect()->assertSessionHasNoErrors();
        $group = $this->group();
        $this->assertSame([$this->employer->id, 7500], [$group->employer_id, $group->monthly_cents]);
        $this->assertAudited(AuditAction::EmployeeGroupChanged, $this->hr, $group, ['change' => 'added', 'monthly_cents' => 7500]);

        $people = $this->employer->employees()->orderBy('id')->limit(3)->get();
        $this->post(route('employer.groups.move'), ['to' => $group->id, 'employee_ids' => $people->pluck('id')->all()])->assertSessionHas('status', 'Moved 3 people.');
        $this->post(route('employer.groups.move'), ['to' => $group->id, 'employee_ids' => [$people[0]->id]])->assertSessionHas('status', 'They were already there.');
        $this->assertSame([7500, $this->employer->monthly_allowance_cents], [$people[0]->fresh()->monthlyCents(), $this->employer->employees()->orderByDesc('id')->first()->monthlyCents()]);
        $this->get(route('employer.groups'))->assertOk()->assertSee('$75.00 a month · 3 people')->assertSee('medical leave');

        $this->post(route('employer.groups.update', $group), ['group_name' => 'Interns 2027', 'monthly' => '80.50'])->assertSessionHas('status');
        $this->assertSame(['Interns 2027', 8050], [$group->refresh()->name, $group->monthly_cents]);
        $this->post(route('employer.groups.archive', $group))->assertSessionHas('error', EmployeeGroups::NOT_EMPTY);

        // One leaves, two go back to the standard amount: then it can be archived, and the leaver isn't in it any more.
        app(EmployeeLeaving::class)->left($people[0], $this->hr);
        $this->post(route('employer.groups.move'), ['to' => 0, 'employee_ids' => [$people[1]->id, $people[2]->id]])->assertSessionHas('status', 'Moved 2 people.');
        $this->post(route('employer.groups.archive', $group))->assertSessionHas('status');
        $this->assertTrue($group->refresh()->isArchived());
        $this->assertSame(0, Employee::whereNotNull('employee_group_id')->count());
        $this->post(route('employer.groups.move'), ['to' => $group->id, 'employee_ids' => [$people[1]->id]])->assertSessionHas('error', EmployeeGroups::ARCHIVED);
        $this->post(route('employer.groups.restore', $group))->assertSessionHas('status');
        $this->assertFalse($group->refresh()->isArchived());
        $this->assertSame($lines, DB::table('credit_ledger_entries')->count(), 'No money line is ever written');
        // Never the name in the audit log.
        $this->assertSame(0, AdminAuditEvent::where('details', 'like', '%Intern%')->count());
    }

    public function test_names_are_one_of_a_kind_and_amounts_are_checked(): void
    {
        $this->add();
        foreach (['Interns', 'INTERNS', ' interns '] as $same) {
            $this->add($same)->assertSessionHasErrors(['group_name' => EmployeeGroups::TAKEN], null, 'group');
        }
        foreach (['0', '0.00', '-5', '1e3', 'free'] as $bad) {
            $this->add('Another', $bad)->assertSessionHasErrors('monthly', null, 'group');
        }
        $this->add('x')->assertSessionHasErrors('group_name', null, 'group');
        $this->add('Another');
        $this->post(route('employer.groups.update', $this->group('Another')), ['group_name' => 'interns', 'monthly' => '75'])->assertSessionHasErrors('group_name', null, 'group'.$this->group('Another')->id);
        $this->assertSame(2, EmployeeGroup::count());

        foreach (range(3, EmployeeGroups::MOST) as $n) {
            EmployeeGroup::create(['employer_id' => $this->employer->id, 'name' => "Fake {$n}", 'monthly_cents' => 100]);
        }
        $this->add('One too many')->assertSessionHasErrors(['group_name' => EmployeeGroups::TOO_MANY], null, 'group');
    }

    public function test_all_or_nobody_and_never_another_employers(): void
    {
        $this->add();
        $other = Employer::create(['name' => 'Other Employer', 'monthly_allowance_cents' => 15000, 'staff_count' => 5, 'district_id' => $this->employer->district_id]);
        $theirs = $this->rosterRow($other);
        $theirGroup = EmployeeGroup::create(['employer_id' => $other->id, 'name' => 'Their fake name', 'monthly_cents' => 100]);
        $mine = $this->rosterRow();
        $gone = $this->rosterRow();
        app(EmployeeLeaving::class)->left($gone, $this->hr);

        foreach ([$theirs, $gone] as $wrong) {
            $this->post(route('employer.groups.move'), ['to' => $this->group()->id, 'employee_ids' => [$mine->id, $wrong->id]])->assertSessionHas('error', EmployeeGroups::NOT_YOURS);
            $this->assertNull($mine->fresh()->employee_group_id);
        }
        $this->post(route('employer.groups.move'), ['to' => $theirGroup->id, 'employee_ids' => [$mine->id]])->assertNotFound();
        foreach (['update' => ['group_name' => 'Taken over', 'monthly' => '5'], 'archive' => [], 'restore' => []] as $what => $with) {
            $this->post(route('employer.groups.'.$what, $theirGroup), $with)->assertNotFound();
        }
        $this->get(route('employer.groups'))->assertOk()->assertDontSee('Their fake name')->assertDontSee($gone->publicLabel());
        $this->assertSame('Their fake name', $theirGroup->fresh()->name);
    }

    public function test_the_shared_demo_login_looks_and_changes_nothing(): void
    {
        $this->add();
        config(['demo.accounts.employer_admin.email' => $this->hr->email]);
        $this->get(route('employer.groups'))->assertOk()->assertSee('Interns')->assertDontSee('Add the group');
        $this->add('Another')->assertForbidden();
        $this->post(route('employer.groups.archive', $this->group()))->assertForbidden();
        $this->post(route('employer.groups.move'), ['to' => 0, 'employee_ids' => [$this->employer->employees()->value('id')]])->assertForbidden();
        $this->assertSame(1, EmployeeGroup::count());
        $this->actingAs($this->signIn(Role::Judge))->get(route('employer.groups'))->assertOk()->assertSee('Read-only view.');
        foreach ([Role::Employee, Role::Merchant, Role::BidAdmin] as $role) {
            $this->actingAs($this->signIn($role))->get(route('employer.groups'))->assertForbidden();
        }
    }

    /** What the Terms, FAQ and Privacy page say: in the app, only the employer's own HR admins see its groups. */
    public function test_local_goods_the_bid_and_judges_have_no_page_that_shows_an_employers_groups(): void
    {
        $other = Employer::create(['district_id' => $this->employer->district_id, 'name' => 'Another Fake Employer', 'monthly_allowance_cents' => 15000, 'staff_count' => 10, 'is_demo' => $this->employer->is_demo]);
        EmployeeGroup::create(['employer_id' => $other->id, 'name' => 'Another fake group', 'monthly_cents' => 7500]);
        $this->add('A fake group name');

        foreach ([Role::PlatformAdmin, Role::BidAdmin, Role::Employee, Role::Merchant] as $role) {
            $this->actingAs($this->signIn($role))->get(route('employer.groups'))->assertForbidden();
        }
        // A judge sees the fictional demo employer's page, never another employer's.
        $this->actingAs($this->signIn(Role::Judge))->get(route('employer.groups'))->assertOk()->assertDontSee('Another fake group');
        // The Admin Audit Log says a group changed, never its name.
        $this->actingAs($this->signIn(Role::PlatformAdmin))->get(route('admin.audit-log'))->assertOk()->assertDontSee('A fake group name');
    }
}
