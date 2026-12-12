<?php

namespace Tests\Concerns;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Invitation;
use App\Models\User;
use App\Services\Invitations\Invitations;

/** Helpers for invite tests (ADR 0047 step 6). */
trait MakesInvitations
{
    /** An HR admin of the lowest-id employer, signed in (TestCase::signIn). */
    protected function hrAdmin(): User
    {
        return $this->signIn(Role::EmployerAdmin);
    }

    protected function firstEmployer(): Employer
    {
        return Employer::orderBy('id')->firstOrFail();
    }

    protected function rosterRow(?Employer $employer = null, string $name = 'Wren Okafor'): Employee
    {
        return Employee::forceCreate(['employer_id' => ($employer ?? $this->firstEmployer())->id, 'display_name' => $name]);
    }

    /** @return array{invitation: Invitation, link: string, key: string} */
    protected function makeInvite(User $by, Role $role = Role::Employee, string $email = 'wren.new@example.test', ?Employee $row = null, ?Employer $employer = null): array
    {
        $employer ??= $this->firstEmployer();
        if ($role === Role::Employee) {
            $row ??= $this->rosterRow($employer);
        }
        $made = app(Invitations::class)->create($by, $employer, $role, $email, $role === Role::Employee ? $row : null);
        $made['key'] = substr($made['link'], strpos($made['link'], '#') + 1);

        return $made;
    }

    /** Opens the link as a browser would (the page posts the part after #). */
    protected function openInvite(string $key)
    {
        return $this->post(route('invite.open'), ['link' => $key]);
    }
}
