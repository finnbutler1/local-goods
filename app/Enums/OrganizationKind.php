<?php

namespace App\Enums;

/**
 * What kind of organization buys credits and gives them out (ADR 0062). Both
 * are rows in `employers` and share one ledger, one wallet and one set of
 * privacy rules; only the words, the occasions and a few pages differ. Never
 * sent to either AI.
 */
enum OrganizationKind: string
{
    case Employer = 'employer';
    case Building = 'building';

    /** On a page's sign: "Employer · Meridian Policy Group". */
    public function label(): string
    {
        return $this === self::Building ? 'Building' : 'Employer';
    }

    /** One of the people it gives credits to. */
    public function person(): string
    {
        return $this === self::Building ? 'resident' : 'employee';
    }

    public function people(): string
    {
        return $this->person().'s';
    }

    /** Someone who runs it here. */
    public function manager(): string
    {
        return $this === self::Building ? 'building manager' : 'HR admin';
    }

    /** What a role is called here. The roles themselves, and what they may do, are the same. */
    public function roleLabel(Role $role): string
    {
        return $this === self::Building
            ? match ($role) {
                Role::EmployerAdmin => 'Building manager',
                Role::Employee => 'Resident',
                default => $role->label(),
            }
        : $role->label();
    }

    /** Where its manager lands. */
    public function homeRoute(): string
    {
        return $this === self::Building ? 'building.home' : Role::EmployerAdmin->dashboardRoute();
    }

    /** @return list<Occasion> what it can give credits for, in the order its pages show them */
    public function occasions(): array
    {
        return $this === self::Building
            ? [Occasion::MoveIn, Occasion::Renewal, Occasion::Referral, Occasion::Monthly]
            : [Occasion::Monthly, ...Occasion::optional()];
    }
}
