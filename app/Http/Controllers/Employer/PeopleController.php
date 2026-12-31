<?php

namespace App\Http\Controllers\Employer;

use App\Enums\Role;
use App\Http\Controllers\Concerns\MakesInvitations;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Models\SignInEmailChange;
use App\Models\User;
use App\Services\Auth\SignInEmailChanges;
use App\Services\EmployeeLeaving;
use App\Services\Employers\EmployerTerms;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Services\Invitations\InvitationRules;
use App\Services\Invitations\Invitations;
use App\Services\Invitations\RosterRows;
use App\Services\Memberships\RevokeMembership;
use App\Support\Confirmations;
use App\Support\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The employer's People page (ADR 0047 step 6): invite employees and other
 * HR admins, see and revoke pending invites, keep the roster, and remove
 * someone's access. Only ever the employer the HR admin is acting for now
 * (CurrentOrganization); another employer's invite, roster row or
 * membership is a 404. Judges look, read-only, at the demo employer.
 */
class PeopleController extends Controller
{
    use MakesInvitations;

    public function show(Request $request, RosterRows $roster): View
    {
        $employer = $this->employer();
        $user = $request->user();

        $employees = $employer->employees()->orderBy('id')->get();
        $editable = $roster->editableIds($employees->pluck('id'), $employees->whereNull('user_id')->pluck('id')->all());
        $pending = Invitation::where('organization_type', OrganizationMembership::TYPE_EMPLOYER)
            ->where('organization_id', $employer->id)->open()->with('employee')->orderBy('expires_at')->get();
        $members = OrganizationMembership::where('organization_type', OrganizationMembership::TYPE_EMPLOYER)
            ->where('organization_id', $employer->id)->active()->with('user')->orderBy('role')->orderBy('id')->get();
        $employeeOf = $employees->whereNotNull('user_id')->keyBy('user_id');

        return view('employer.people', [
            'employer' => $employer,
            'readOnly' => $user->isReadOnly(),
            'refusal' => ($rule = InvitationRules::refusal($user, $employer)) ?? (EmployerTerms::pending($employer) ? EmployerTerms::message($employer) : null),
            'ruleRefusal' => $rule,
            'termsPending' => EmployerTerms::pending($employer),
            'pending' => $pending,
            'members' => $members->map(fn (OrganizationMembership $m) => [
                'membership' => $m,
                'label' => $this->labelFor($m, $employeeOf->get($m->user_id)),
                'you' => $m->user_id === $user->id,
            ]),
            'invitable' => $employees->filter(fn (Employee $e) => $e->user_id === null ? ! $e->hasLeft()
                : ! $members->contains(fn ($m) => $m->user_id === $e->user_id && $m->role === Role::Employee)),
            'pendingFor' => $pending->pluck('employee_id')->filter()->flip(),
            'roster' => $employees,
            // Local Goods was asked to move the sign-in of someone who left, and asks HR whether they did (ADR 0061).
            'moves' => SignInEmailChange::byLocalGoods()->open()->whereNull('hr_confirmed_at')->whereIn('user_id', $employeeOf->keys())->orderBy('id')->get()
                ->map(fn (SignInEmailChange $c) => ['change' => $c, 'employee' => $employeeOf->get($c->user_id)]),
            'editable' => $editable->flip(),
        ]);
    }

    public function storeInvitation(Request $request, Invitations $invitations): Response
    {
        return $this->createInvitation($request, $this->employer(), $invitations);
    }

    public function revoke(Request $request, Invitation $invitation, Invitations $invitations): Response
    {
        $this->ownInvitation($invitation);

        return $this->revokeInvitation($request, $invitation, $invitations);
    }

    public function renew(Request $request, Invitation $invitation, Invitations $invitations): Response
    {
        $this->ownInvitation($invitation);

        return $this->renewInvitation($request, $invitation, $invitations);
    }

    public function storeRoster(Request $request, RosterRows $roster, FormSubmissions $forms): Response
    {
        $employer = $this->employer();
        $this->mayManage($request->user(), $employer);
        $name = $request->validateWithBag('roster', ['display_name' => ['required', 'string', 'min:2', 'max:80']])['display_name'];

        return $forms->once($request, FormSubmissions::ROSTER, ['employer' => $employer->id, 'name' => trim($name)], function (FormAttempt $attempt) use ($roster, $employer, $name) {
            DB::transaction(fn () => $attempt->finish(['id' => $roster->add($employer, $name)->id]));

            return null;
        });
    }

    public function updateRoster(Request $request, Employee $employee, RosterRows $roster): RedirectResponse
    {
        $this->editableRow($request->user(), $employee, $roster);
        $name = $request->validateWithBag('rename'.$employee->id, ['display_name' => ['required', 'string', 'min:2', 'max:80']])['display_name'];
        try {
            $row = $roster->rename($this->employer(), $employee, $name);
        } catch (InvalidArgumentException) {
            abort(404);
        }

        return redirect()->to(route('employer.people').'#roster')->with('status', 'Changed the name of '.$row->publicLabel().'.');
    }

    public function destroyRoster(Request $request, Employee $employee, RosterRows $roster): Response
    {
        $this->editableRow($request->user(), $employee, $roster);
        if ($ask = Confirmations::removeRosterRow($employee)->unconfirmed($request)) {
            return $ask;
        }
        try {
            $roster->remove($this->employer(), $employee);
        } catch (InvalidArgumentException) {
            abort(404);
        }

        return redirect()->to(route('employer.people').'#roster')->with('status', 'Removed '.$employee->publicLabel().' from the '.($this->employer()->isBuilding() ? 'list.' : 'roster.'));
    }

    /** "They've left" (ADR 0061): new gifts stop; the wallet, its credits and the sign-in stay theirs. */
    public function left(Request $request, Employee $employee, EmployeeLeaving $leaving): Response
    {
        $this->ownRow($request->user(), $employee);
        if (! $employee->hasLeft() && ($ask = Confirmations::employeeLeft($employee)->unconfirmed($request))) {
            return $ask;
        }
        $back = redirect()->to(route('employer.people').'#roster');
        try {
            $changed = $leaving->left($employee, $request->user());
        } catch (InvalidArgumentException $e) {
            return $back->with('error', $e->getMessage());
        }
        $stillHr = $employee->user_id !== null && OrganizationMembership::matching($employee->user_id, OrganizationMembership::TYPE_EMPLOYER, $employee->employer_id, Role::EmployerAdmin->value)->active()->exists();

        [$gone, $manager] = $this->employer()->isBuilding() ? ['moved out', 'building manager'] : ['left', 'HR admin'];

        return $back->with('status', $employee->publicLabel().($changed ? " is marked as {$gone}. They get no new credits, and keep what they have." : " was already marked as {$gone}.")
            .($stillHr ? " They still have {$manager} access: remove it under People with access." : ''));
    }

    /** "They're back": gifts can start again. Their work email isn't trusted again by this (SignInEmail). */
    public function back(Request $request, Employee $employee, EmployeeLeaving $leaving): RedirectResponse
    {
        $this->ownRow($request->user(), $employee);
        $number = $employee->payroll_number;
        $changed = $leaving->back($employee, $request->user());
        $lostNumber = $changed && $number !== null && $employee->payroll_number === null;

        return redirect()->to(route('employer.people').'#roster')
            ->with('status', $employee->publicLabel().($changed ? ' is back. You can give them credits again.'.($lostNumber ? ' Someone else on your roster has their old payroll number now, so it was removed from this record.' : '') : ' wasn\'t marked as '.($this->employer()->isBuilding() ? 'moved out.' : 'left.')));
    }

    /** HR's word that this person worked here and left. HR is told nothing else about the move. */
    public function confirmMove(Request $request, SignInEmailChange $signInEmailChange, SignInEmailChanges $changes): RedirectResponse
    {
        return $this->answerMove($request, $signInEmailChange, fn () => $changes->hrConfirms($signInEmailChange, $request->user()), 'Thank you. Local Goods does the rest.');
    }

    public function refuseMove(Request $request, SignInEmailChange $signInEmailChange, SignInEmailChanges $changes): RedirectResponse
    {
        return $this->answerMove($request, $signInEmailChange, fn () => $changes->stop($signInEmailChange, $request->user()), 'Thank you. Nothing was moved.');
    }

    private function answerMove(Request $request, SignInEmailChange $change, callable $do, string $done): RedirectResponse
    {
        abort_unless($change->isByLocalGoods(), 404);
        $this->ownRow($request->user(), Employee::where('user_id', $change->user_id)->where('employer_id', $this->employer()->id)->firstOrFail());
        $back = redirect()->route('employer.people');
        try {
            $do();
        } catch (InvalidArgumentException $e) {
            return $back->with('error', $e->getMessage());
        }

        return $back->with('status', $done);
    }

    public function editAccess(Request $request, OrganizationMembership $membership): View
    {
        $label = $this->ownMembership($request->user(), $membership);

        $wallet = $membership->role === Role::Employee ? Employee::where('employer_id', $membership->organization_id)->where('user_id', $membership->user_id)->first() : null;

        return view('employer.remove-access', [
            // "They've left" is what HR wants for someone who left their job (ADR 0061).
            'wallet' => $wallet,
            'membership' => $membership,
            'label' => $label,
            'confirmation' => Confirmations::removeEmployerAccess($membership, $label),
        ]);
    }

    public function revokeAccess(Request $request, OrganizationMembership $membership, RevokeMembership $revoke): Response
    {
        $label = $this->ownMembership($request->user(), $membership);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];

        if ($membership->isActive() && ($ask = Confirmations::removeEmployerAccess($membership, $label)->unconfirmed($request))) {
            return $ask;
        }

        try {
            $revoke->revoke($membership, $request->user(), $reason);
        } catch (InvalidArgumentException $e) {
            return redirect()->route('employer.memberships.edit', $membership)->with('error', $e->getMessage());
        }

        return redirect()->to(route('employer.people').'#with-access')
            ->with('status', "Removed {$label}'s access as ".$membership->roleLabel().'. It ends on their next page.');
    }

    protected function backTo(): string
    {
        return route('employer.people');
    }

    private function employer(): Employer
    {
        return app(CurrentOrganization::class)->employer() ?? abort(404);
    }

    private function mayManage(User $user, Employer $employer): void
    {
        if ($reason = InvitationRules::refusal($user, $employer)) {
            abort(403, $reason);
        }
    }

    /** Another employer's invite: as if it didn't exist. */
    private function ownInvitation(Invitation $invitation): void
    {
        abort_unless($invitation->organization_type === OrganizationMembership::TYPE_EMPLOYER
            && $invitation->organization_id === $this->employer()->id, 404);
    }

    /** Another employer's person: as if they didn't exist. */
    private function ownRow(User $user, Employee $employee): void
    {
        $employer = $this->employer();
        abort_unless($employee->employer_id === $employer->id, 404);
        $this->mayManage($user, $employer);
    }

    private function editableRow(User $user, Employee $employee, RosterRows $roster): void
    {
        $this->ownRow($user, $employee);
        abort_unless($roster->mayEdit($employee), 404);
    }

    /** Checks the membership is this employer's, an employee or HR admin one, and says how to name it. */
    private function ownMembership(User $user, OrganizationMembership $membership): string
    {
        $employer = $this->employer();
        abort_unless($membership->organization_type === OrganizationMembership::TYPE_EMPLOYER
            && $membership->organization_id === $employer->id
            && in_array($membership->role, InvitationRules::ROLES, true), 404);
        $this->mayManage($user, $employer);

        $employee = $membership->role === Role::Employee
            ? Employee::where('employer_id', $employer->id)->where('user_id', $membership->user_id)->first()
            : null;

        return $this->labelFor($membership, $employee);
    }

    /** Initials only, never an employee's name (EmployeeNamePrivacyTest). */
    private function labelFor(OrganizationMembership $m, ?Employee $employee): string
    {
        if ($employee !== null) {
            return $employee->publicLabel();
        }

        return User::initialsOf((string) $m->user?->name) ?: 'This login';
    }
}
