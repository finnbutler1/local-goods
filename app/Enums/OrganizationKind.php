<?php

namespace App\Enums;

use App\Http\Middleware\EnsureOrganizationKind;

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

    /** Who decides, said right after AI_NOTICE. */
    public const WHO_DECIDES = 'Small payments go through if it finds nothing wrong. A person decides every payment it holds and every larger one.';

    /** How far this is. Never say that landlords shaped it or gave feedback (Finn, 2026-12-30). */
    public const EARLY = 'Early concept. We\'re looking for feedback from landlords and property managers.';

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

    /** What one of its people calls it: "your employer", "your building". */
    public function giver(): string
    {
        return $this === self::Building ? 'building' : 'employer';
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

    /** The address of a page the two share: route name of the employer's => the building's own (EnsureOrganizationKind). */
    public function page(string $employerRoute): string
    {
        return $this === self::Building ? EnsureOrganizationKind::INSTEAD[$employerRoute] : $employerRoute;
    }

    /** Under the logo on its people's signed-in pages. */
    public function tagline(): string
    {
        return (string) config($this === self::Building ? 'localgoods.tagline_home' : 'localgoods.tagline');
    }

    /** Where its manager lands. */
    public function homeRoute(): string
    {
        return $this === self::Building ? 'building.home' : Role::EmployerAdmin->dashboardRoute();
    }

    /** Where the people it gives credits to land: the same wallet, at a neutral address for a resident. */
    public function walletRoute(): string
    {
        return $this === self::Building ? 'resident.wallet' : 'employee.wallet';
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
            'people' => ['label' => 'Residents', 'short' => 'Residents', 'route' => 'building.residents'] + $usual['people'],
            'billing' => ['route' => 'building.billing'] + $usual['billing'],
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
