<?php

namespace Tests\Feature;

use App\Models\CreditAllocation;
use App\Models\Employee;
use App\Models\EmployeeGroup;
use App\Services\Sandbox\SandboxRoutes;
use App\Services\Sandbox\SandboxTemplateBuilder;
use App\Services\Solvency\SolvencyCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/** "Try it yourself" has HR's whole month (ADR 0061): groups, repeat last month, a file of people, leaving and billing. */
class SandboxEasierMonthsTest extends TestCase
{
    use RefreshDatabase, UsesSandboxes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandboxes();
        $this->startSandbox();
        $this->switchRole('employer');
    }

    public function test_two_example_groups_never_jordan(): void
    {
        $groups = $this->insideSandbox(fn () => EmployeeGroup::withCount('employees')->orderBy('id')->get());
        $this->assertSame(SandboxTemplateBuilder::GROUPS, $groups->mapWithKeys(fn ($g) => [$g->name => [$g->monthly_cents, $g->employees_count]])->all());
        $this->assertNull($this->insideSandbox(fn () => Employee::orderBy('id')->firstOrFail()->employee_group_id));
        $this->sandboxGet(route('employer.groups'))->assertOk()->assertSee('Interns')->assertSee('Front Desk')->assertSee('$75.00 a month');
        // Only in a sandbox: the demo seed has none.
        $this->assertSame(0, EmployeeGroup::count());
    }

    public function test_the_checklist_opens_each_step_as_its_role(): void
    {
        $home = $this->sandboxGet(route('sandbox.home'))->assertOk();
        foreach (SandboxRoutes::CHECKLIST as $step => [$title, , $role, $route]) {
            $home->assertSee($title);
            if ($step > SandboxRoutes::EMPLOYER_JOIN_STEP) {
                $this->sandboxPost(route('sandbox.role'), ['role' => $role, 'step' => $step])->assertRedirect(route($route, $step === SandboxRoutes::BUILDING_REPORT_STEP ? ['period' => '2026-10'] : []));
                $this->sandboxGet(route($route))->assertOk();
            }
        }
        $home->assertSee('The sandbox sends no email, so one part is only explained here')->assertSee('an email address of their own');
    }

    public function test_last_month_is_repeated_once_with_the_group_amounts(): void
    {
        $this->sandboxPost(route('employer.purchases.store'), ['purchase_amount' => '500'])->assertSessionHasNoErrors();
        $page = $this->sandboxGet(route('employer.monthly'))->assertOk()->getContent();
        preg_match('/name="seen" value="([^"]+)"/', $page, $seen);
        preg_match('/name="month" value="([^"]+)"/', $page, $month);
        preg_match_all('/name="employee_ids\[\]" value="(\d+)" data-cents="(\d+)"/', $page, $rows, PREG_SET_ORDER);
        $this->assertNotEmpty($rows, 'Someone still waits for this month\'s gift');
        // One person from a group, at its amount.
        $row = collect($rows)->first(fn ($r) => (int) $r[2] !== 15000);
        $this->assertNotNull($row, 'The example groups show on the page');
        $this->assertStringContainsString('data-last-cover="employee"', $page, 'The sample gifts have a choice, so last month\'s shows');
        $before = $this->insideSandbox(fn () => CreditAllocation::count());
        $send = ['month' => $month[1], 'seen' => $seen[1], 'employee_ids' => [$row[1]], 'tax_cover' => 'employee'];
        $this->sandboxPost(route('employer.monthly.store'), $send);
        $this->sandboxPost(route('employer.monthly.store'), $send);
        $given = $this->insideSandbox(fn () => CreditAllocation::orderByDesc('id')->first());
        $this->assertSame($before + 1, $this->insideSandbox(fn () => CreditAllocation::count()));
        $this->assertSame([(int) $row[1], (int) $row[2]], [$given->employee_id, $given->amount_cents]);
        $this->assertTrue($this->insideSandbox(fn () => app(SolvencyCheck::class)->history()->passed()));
    }

    public function test_the_sample_file_is_added_with_its_groups_and_nobody_is_emailed(): void
    {
        Mail::fake();
        $sample = $this->sandboxGet(route('employer.upload.sample'))->assertOk()->streamedContent();
        $this->assertStringContainsString('@sandbox.invalid,Interns', $sample);
        $this->assertStringContainsString('@sandbox.invalid,"Front Desk"', str_replace(',Front Desk', ',"Front Desk"', $sample));
        $checked = $this->sandboxPost(route('employer.upload.check'), ['file' => UploadedFile::fake()->createWithContent('people.csv', $sample)])->assertOk()->assertSee('3 ready')->getContent();
        preg_match('/name="list" value="([^"]+)"/', $checked, $list);
        $people = $this->insideSandbox(fn () => Employee::count());
        $this->sandboxPost(route('employer.upload.store'), ['list' => $list[1], 'rows' => ['2', '3', '4']])->assertSessionMissing('error');
        $added = $this->insideSandbox(fn () => Employee::orderByDesc('id')->limit(3)->get()->reverse()->map(fn ($e) => [$e->display_name, $e->group?->name, $e->invite_email])->values()->all());
        $this->assertSame([['Alex Sample', 'Interns', null], ['Briar Sample', 'Front Desk', null], ['Casey Sample', null, null]], $added);
        $this->assertSame($people + 3, $this->insideSandbox(fn () => Employee::count()));
        Mail::assertNothingSent();
    }

    public function test_billing_and_a_receipt_open(): void
    {
        $page = $this->sandboxGet(route('employer.billing'))->assertOk()->assertSee('Test mode: no real money was charged.')->getContent();
        preg_match('~href="[^"]*(/employer/billing/[^"]+)"~', $page, $link);
        $this->sandboxGet($link[1])->assertOk()->assertSee('It is not a tax invoice');
    }
}
