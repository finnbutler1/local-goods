<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Invitation;
use App\Services\Email\InviteEmails;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Services\Invitations\Invitations;
use App\Support\Confirmations;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Making, revoking and renewing invite links, shared by the employer's
 * People page, the BID People page and the platform admin's Invitations
 * page (ADR 0047 steps 6 and 7).
 * The link is flashed once (new_invitation_link) and never shown again;
 * with email on it is also emailed (ADR 0047 step 10). Sent twice, it is one
 * invite and one email; the link can't be shown again, so the repeat says so (ADR 0052).
 */
trait MakesInvitations
{
    /** Where to go back to after an invite action. */
    abstract protected function backTo(): string;

    protected function createInvitation(Request $request, Employer $employer, Invitations $invitations): Response
    {
        $data = $request->validateWithBag('invite', [
            'role' => ['required', Rule::in([Role::Employee->value, Role::EmployerAdmin->value])],
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'employee_id' => ['nullable', 'integer'],
        ], ['employee_id.integer' => Invitations::PICK_ROSTER_ROW]);
        $role = Role::from($data['role']);
        $employee = $role === Role::Employee && ! empty($data['employee_id'])
            ? Employee::where('employer_id', $employer->id)->find($data['employee_id'])
            : null;

        return $this->makeOnce($request, $employer, $role, $data['email'], $invitations, 'invite', $employee, $data['employee_id'] ?? null);
    }

    /**
     * An invite for one role at a merchant or district, or for an HR admin
     * at an employer (BID People, the platform admin's Invitations page,
     * ADR 0047 step 7): an email only, no roster row. The controller has
     * already checked the organization is one it may show (else 404).
     * $bag is the error bag, and the id of the form's section to go back to.
     */
    protected function createInvitationFor(Request $request, Model $organization, Role $role, Invitations $invitations, string $bag = 'invite'): Response
    {
        $email = $request->validateWithBag($bag, ['email' => ['required', 'string', 'email:rfc', 'max:254']])['email'];

        return $this->makeOnce($request, $organization, $role, $email, $invitations, $bag);
    }

    private function makeOnce(Request $request, Model $organization, Role $role, string $email, Invitations $invitations, string $bag, ?Employee $employee = null, mixed $employeeId = null): Response
    {
        $asked = ['organization' => Invitation::typeOf($organization).':'.$organization->getKey(), 'role' => $role->value, 'email' => strtolower(trim($email)),
            'employee' => $employeeId === null ? null : (int) $employeeId];

        return app(FormSubmissions::class)->once($request, FormSubmissions::actionOf($request), $asked, function (FormAttempt $attempt) use ($request, $organization, $role, $email, $invitations, $bag, $employee) {
            try {
                $made = $invitations->create($request->user(), $organization, $role, $email, $employee, fn (Invitation $invitation) => $attempt->finish(['id' => $invitation->id]));
            } catch (InvalidArgumentException $e) {
                return redirect()->to($this->backTo().'#'.$bag)->withInput()
                    ->withErrors([$this->fieldFor($e->getMessage()) => $e->getMessage()], $bag);
            }

            return $this->showLinkOnce($made, 'Invite made for '.$made['invitation']->email.'.');
        });
    }

    protected function revokeInvitation(Request $request, Invitation $invitation, Invitations $invitations): Response
    {
        if ($ask = Confirmations::revokeInvitation($invitation)->unconfirmed($request)) {
            return $ask;
        }
        try {
            $invitations->revoke($invitation, $request->user());
        } catch (InvalidArgumentException $e) {
            return redirect()->to($this->backTo().'#pending-invites')->with('error', $e->getMessage());
        }

        return redirect()->to($this->backTo().'#pending-invites')->with('status', 'Revoked the invite for '.$invitation->email.'. Its link no longer works.');
    }

    protected function renewInvitation(Request $request, Invitation $invitation, Invitations $invitations): Response
    {
        if ($ask = Confirmations::newInvitationLink($invitation)->unconfirmed($request)) {
            return $ask;
        }

        return app(FormSubmissions::class)->once($request, FormSubmissions::actionOf($request), ['invitation' => $invitation->id], function (FormAttempt $attempt) use ($request, $invitation, $invitations) {
            try {
                $made = $invitations->newLink($invitation, $request->user(), fn (Invitation $new) => $attempt->finish(['id' => $new->id]));
            } catch (InvalidArgumentException $e) {
                return redirect()->to($this->backTo().'#pending-invites')->with('error', $e->getMessage());
            }

            return $this->showLinkOnce($made, 'New link made for '.$made['invitation']->email.'. The old one no longer works.');
        });
    }

    /**
     * Emails the link (ADR 0047 step 10; the invite's transaction has
     * committed) and shows the copy link once, either way.
     *
     * @param  array{invitation: Invitation, link: string, email_link?: ?string}  $made
     */
    private function showLinkOnce(array $made, string $status): RedirectResponse
    {
        $invitation = $made['invitation'];

        return redirect()->to($this->backTo().'#new-invite-link')
            ->with('status', $status)
            ->with('new_invitation_link', [
                'url' => $made['link'],
                'email' => $invitation->email,
                'until' => $invitation->expires_at->timezone('America/New_York')->format('F j, Y \a\t g:i A'),
                'emailed' => InviteEmails::line(app(InviteEmails::class)->send($made), $invitation->email),
            ]);
    }

    private function fieldFor(string $message): string
    {
        return in_array($message, [Invitations::PICK_ROSTER_ROW, Invitations::ALREADY_PENDING_PERSON, Invitations::ROSTER_ROW_TAKEN, Invitations::LEFT_WITHOUT_LOGIN, Invitations::NO_ROSTER_ROW_FOR_ADMIN], true)
            ? 'employee_id'
            : (in_array($message, [Invitations::ALREADY_PENDING_EMAIL, Invitations::DEMO_EMAIL, Invitations::SANDBOX_EMAIL, Invitations::LIVE_SANDBOX_EMAIL], true) ? 'email' : 'form');
    }
}
