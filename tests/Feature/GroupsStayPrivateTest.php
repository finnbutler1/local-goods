<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeGroup;
use App\Models\Employer;
use App\Services\EmployeeGroups;
use App\Services\EmployerMetrics;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\MakesInvitations;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * A group must never be a way around the five-person rule (ADR 0061): a group
 * of one, with a figure beside it, is one person's spending. So nothing that
 * shows spending, participation or what is left may read a group, and neither
 * AI is ever sent one (FraudInputLeavingTest). NosyHrAdminTest tries it out.
 */
class GroupsStayPrivateTest extends TestCase
{
    use MakesInvitations, RefreshDatabase, SeedsOnAFixedDate;

    /** The only files that may name a group, and why. Never a report, a figure, a file, an email or either AI's input. */
    private const MAY = [
        'app/Models/EmployeeGroup.php' => 'the record',
        'app/Models/Employee.php' => 'the link, and the person\'s own monthly amount',
        'app/Services/EmployeeGroups.php' => 'the only writer',
        'app/Http/Controllers/Employer/GroupController.php' => 'the page',
        'resources/views/employer/groups.blade.php' => 'the page',
        'app/Enums/AuditAction.php' => 'the audit line: numbers only',
        'app/Support/AuditLineText.php' => 'the audit line\'s words',
        'app/Services/Forms/RecordResults.php' => 'whose a sent form is',
        'app/Services/DemoResetter.php' => 'the list of demo tables',
        'app/Services/Roster/ListUpload.php' => 'puts new people in the group their row names; HR only',
        'app/Services/Sandbox/SandboxTemplateBuilder.php' => 'the two example groups of Try it yourself, fictional',
        'app/Http/Controllers/Employer/ListUploadController.php' => 'the example groups in the sandbox\'s sample file',
        'app/Services/MonthlyGifts.php' => 'each person\'s monthly amount, for the gift; never the group\'s name',
        'routes/web.php' => 'the addresses',
    ];

    public function test_no_other_code_reads_a_group(): void
    {
        $found = [];
        foreach (['app', 'resources/views', 'resources/prompts', 'routes', 'database/seeders', 'config'] as $folder) {
            foreach (File::allFiles(base_path($folder)) as $file) {
                if (preg_match('/employee_?group|->group\b(?!\()|[\'"]group[\'"]\s*\)\s*->with|monthlyCents/i', $file->getContents()) === 1) {
                    $found[] = str_replace(base_path().'/', '', $file->getPathname());
                }
            }
        }
        // The wallet shows the person their own amount, never a group.
        $wallet = File::get(resource_path('views/employee/wallet.blade.php'));
        $this->assertSame(1, substr_count($wallet, 'monthlyCents'));
        $this->assertDoesNotMatchRegularExpression('/employee_?group|->group\b/i', $wallet);

        $this->assertEqualsCanonicalizing([...array_keys(self::MAY), 'resources/views/employee/wallet.blade.php'], $found);
    }

    /** Moving people, one at a time or all at once, changes no figure on any page or file but the Groups page. */
    public function test_moving_people_changes_no_figure(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $hr = $this->hrAdmin();
        $employer = Employer::orderBy('id')->firstOrFail();
        $pages = ['employer.dashboard', 'employer.reports', 'employer.reports.csv'];
        $look = function () use ($employer, $pages, $hr) {
            $this->actingAs($hr);
            $all = [app(EmployerMetrics::class)->for($employer->fresh())];
            foreach ($pages as $page) {
                $response = $this->get(route($page))->assertOk();
                $all[] = preg_replace(['/nonce="[^"]+"/', '/name="(_token|request_key)" value="[^"]+"/', '/content="[A-Za-z0-9]{40}"/', '/data-token="[^"]+"/', '/\d+:\d\d [AP]M/'], '',
                    str_contains((string) $response->headers->get('Content-Disposition'), 'attachment') ? $response->streamedContent() : $response->getContent());
            }

            return $all;
        };
        $look();
        $before = $look();
        $groups = app(EmployeeGroups::class);
        $group = $groups->add($employer, 'A fake group name', 7500, $hr);
        foreach (Employee::where('employer_id', $employer->id)->orderBy('id')->limit(4)->pluck('id') as $id) {
            $groups->move($employer, [$id], $group, $hr);
            $this->assertEquals($before, $look());
        }
        $this->assertStringNotContainsString('A fake group name', implode(' ', array_filter($before, is_string(...))));

        // Nobody but HR ever reads the name: not the person in it, and not through a record made into JSON.
        $this->assertArrayNotHasKey('name', EmployeeGroup::sole()->toArray());
    }
}
