<?php

namespace Tests\Concerns;

use App\Enums\OrganizationKind;
use App\Enums\Role;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;

/** Fictional residential buildings (ADR 0062). Only tests and the sandbox builder make one. */
trait MakesBuildings
{
    /** @param  array<string, int|null>  $amounts  occasion column => cents, over the usual ones */
    protected function makeBuilding(string $name, int $district, int $residents = 0, ?User $manager = null, array $amounts = []): Employer
    {
        $building = (new Employer(['name' => $name, 'district_id' => $district, 'monthly_allowance_cents' => 2500,
            'move_in_cents' => 10000, 'renewal_cents' => 7500, 'referral_cents' => 5000, ...$amounts]))->forceFill(['kind' => OrganizationKind::Building->value]);
        $building->save();
        for ($n = 1; $n <= $residents; $n++) {
            Employee::create(['employer_id' => $building->id, 'display_name' => "Test Resident{$n}"]);
        }
        if ($manager !== null) {
            OrganizationMembership::ensure($manager, Role::EmployerAdmin, $building);
        }

        return $building->fresh();
    }
}
