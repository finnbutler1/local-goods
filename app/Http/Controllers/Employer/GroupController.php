<?php

namespace App\Http\Controllers\Employer;

use App\Http\Controllers\Controller;
use App\Models\EmployeeGroup;
use App\Models\Employer;
use App\Models\User;
use App\Services\EmployeeGroups;
use App\Services\Employers\EmployerTerms;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Services\Invitations\InvitationRules;
use App\Support\CurrentOrganization;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Groups (ADR 0061): people with a monthly amount of their own. The page shows
 * names, amounts and who is in each, never spending, participation or what is
 * left. Who may change them is who may manage the roster.
 */
class GroupController extends Controller
{
    public function __construct(private CurrentOrganization $current, private EmployeeGroups $groups) {}

    public function show(Request $request): View
    {
        $employer = $this->employer();
        $people = $employer->employees()->whereNull('left_at')->orderBy('id')->get();
        $all = EmployeeGroup::where('employer_id', $employer->id)->orderBy('name')->orderBy('id')->get();
        $refusal = InvitationRules::refusal($request->user(), $employer);

        return view('employer.groups', [
            'employer' => $employer,
            'readOnly' => $request->user()->isReadOnly(),
            'refusal' => $refusal,
            'mayArchive' => $refusal === null && ! $request->user()->isReadOnly(),
            'termsPending' => EmployerTerms::pending($employer),
            'groups' => $all->reject->isArchived()->values(),
            'archived' => $all->filter->isArchived()->values(),
            'people' => $people,
            'inGroup' => $people->groupBy(fn ($e) => (int) $e->employee_group_id),
        ]);
    }

    public function store(Request $request, FormSubmissions $forms): Response
    {
        $employer = $this->mayManage($request->user());
        $data = $this->validated($request, 'group');

        return $forms->once($request, FormSubmissions::GROUP, ['employer' => $employer->id, 'name' => $data['name'], 'cents' => $data['cents']], function (FormAttempt $attempt) use ($employer, $data, $request) {
            try {
                $this->groups->add($employer, $data['name'], $data['cents'], $request->user(), fn (EmployeeGroup $made) => $attempt->finish(['id' => $made->id]));
            } catch (InvalidArgumentException|UniqueConstraintViolationException $e) {
                return $this->back('add')->withInput($request->only('group_name', 'monthly'))
                    ->withErrors(['group_name' => $e instanceof InvalidArgumentException ? $e->getMessage() : EmployeeGroups::TAKEN], 'group');
            }

            return null;
        });
    }

    public function update(Request $request, EmployeeGroup $employeeGroup): RedirectResponse
    {
        $this->own($request->user(), $employeeGroup);
        $data = $this->validated($request, 'group'.$employeeGroup->id);
        try {
            $this->groups->change($employeeGroup, $data['name'], $data['cents'], $request->user());
        } catch (InvalidArgumentException|UniqueConstraintViolationException $e) {
            return $this->back('groups')->withErrors(['group_name' => $e instanceof InvalidArgumentException ? $e->getMessage() : EmployeeGroups::TAKEN], 'group'.$employeeGroup->id);
        }

        return $this->back('groups')->with('status', 'Saved.');
    }

    public function move(Request $request): RedirectResponse
    {
        $employer = $this->mayManage($request->user());
        $data = $request->validateWithBag('move', [
            'to' => ['required', 'integer', 'min:0'], 'employee_ids' => ['required', 'array', 'max:5000'], 'employee_ids.*' => ['integer'],
        ], ['to.*' => 'Choose a group.', 'employee_ids.*' => 'Choose at least one person.']);
        $to = (int) $data['to'] === 0 ? null : EmployeeGroup::where('employer_id', $employer->id)->findOrFail($data['to']);

        return $this->answer(function () use ($employer, $data, $to, $request) {
            $moved = $this->groups->move($employer, array_map(intval(...), $data['employee_ids']), $to, $request->user());

            return $moved === 0 ? 'They were already there.' : ($moved === 1 ? 'Moved 1 person.' : "Moved {$moved} people.");
        });
    }

    public function archive(Request $request, EmployeeGroup $employeeGroup): RedirectResponse
    {
        $this->own($request->user(), $employeeGroup);

        return $this->answer(function () use ($request, $employeeGroup) {
            $this->groups->archive($employeeGroup, $request->user());

            return 'Archived. You can bring it back below.';
        });
    }

    public function restore(Request $request, EmployeeGroup $employeeGroup): RedirectResponse
    {
        $this->own($request->user(), $employeeGroup);

        return $this->answer(function () use ($request, $employeeGroup) {
            $this->groups->restore($employeeGroup, $request->user());

            return 'The group is back, with nobody in it.';
        });
    }

    private function answer(callable $do): RedirectResponse
    {
        try {
            return $this->back('groups')->with('status', $do());
        } catch (InvalidArgumentException $e) {
            return $this->back('groups')->with('error', $e->getMessage());
        }
    }

    /** @return array{name: string, cents: int} */
    private function validated(Request $request, string $bag): array
    {
        $data = $request->validateWithBag($bag, [
            'group_name' => ['required', 'string', 'min:2', 'max:60'],
            'monthly' => ['required', EmployerDashboardController::DOLLARS, 'not_regex:/^0+(\.0+)?$/'],
        ], ['monthly.*' => 'Enter dollars like 150 or 150.00.']);

        return ['name' => trim($data['group_name']), 'cents' => Money::toCents($data['monthly'])];
    }

    private function back(string $part): RedirectResponse
    {
        return redirect()->to(route('employer.groups').'#'.$part);
    }

    private function employer(): Employer
    {
        return $this->current->employer() ?? abort(404);
    }

    private function own(User $user, EmployeeGroup $group): void
    {
        abort_unless($group->employer_id === $this->employer()->id, 404);
        $this->mayManage($user);
    }

    private function mayManage(User $user): Employer
    {
        $employer = $this->employer();
        abort_if(($refusal = InvitationRules::refusal($user, $employer)) !== null, 403, (string) $refusal);

        return $employer;
    }
}
