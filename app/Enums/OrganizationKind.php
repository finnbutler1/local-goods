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

    /** On every page about residents' payments (ADR 0062): neither AI was tested on them. */
    public const AI_NOTICE = 'Never tested on residential payments. Our accuracy figures come from employee-style cases.';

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

    /**
     * A building manager's own menu; null = the role's usual one.
     *
     * @return array<string, array{label: string, short: string, route: string, icon: string}>|null
     */
    public function managerNavigation(): ?array
    {
        if ($this !== self::Building) {
            return null;
        }
        $usual = Role::EmployerAdmin->navigation();

        return [
            'dashboard' => ['label' => 'Building Home', 'short' => 'Home', 'route' => 'building.home'] + $usual['dashboard'],
            'give' => ['label' => 'Give Credits', 'short' => 'Give', 'route' => 'building.give', 'icon' => 'M12 4.5v15m7.5-7.5h-15'],
            'people' => ['label' => 'Residents', 'short' => 'Residents'] + $usual['people'],
            'billing' => $usual['billing'],
            'reports' => ['route' => 'building.reports'] + $usual['reports'],
        ];
    }

    /** @return list<Occasion> what it can give credits for, in the order its pages show them */
    public function occasions(): array
    {
        return $this === self::Building
            ? [Occasion::MoveIn, Occasion::Renewal, Occasion::Referral, Occasion::Monthly]
            : [Occasion::Monthly, ...Occasion::optional()];
    }
}
