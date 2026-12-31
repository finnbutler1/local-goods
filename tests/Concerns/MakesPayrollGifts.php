<?php

namespace Tests\Concerns;

use App\Enums\Occasion;
use App\Enums\Role;
use App\Enums\TaxCover;
use App\Models\CreditAllocation;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\CreditLedger;
use Illuminate\Support\Carbon;

/** A small synthetic employer with an HR admin, people and gifts, for the payroll tests (ADR 0065). Use with PlacesMerchantsInTheDistrict. */
trait MakesPayrollGifts
{
    protected Employer $employer;

    protected User $hr;

    protected function makePayrollEmployer(string $name = 'Example Employer'): Employer
    {
        $this->employer = Employer::create(['name' => $name, 'monthly_allowance_cents' => 5000, 'staff_count' => 20, 'district_id' => $this->inTheDistrict()['district_id']]);
        $this->hr = User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create();
        $this->joinAsHr($this->hr, $this->employer);
        app(CreditLedger::class)->purchase($this->employer, 1000000, 'TEST-'.$this->employer->id);

        return $this->employer;
    }

    protected function joinAsHr(User $user, Employer $employer): void
    {
        OrganizationMembership::ensure($user, Role::EmployerAdmin, $employer);
    }

    protected function person(string $name, ?Employer $employer = null): Employee
    {
        return Employee::create(['employer_id' => ($employer ?? $this->employer)->id, 'display_name' => $name]);
    }

    protected function gift(Employee $to, int $cents = 5000, ?TaxCover $cover = TaxCover::Employee, ?string $dc = null, Occasion $occasion = Occasion::Recognition): CreditAllocation
    {
        return app(CreditLedger::class)->allocate($to->employer, $to, $cents, $dc === null ? null : $this->dcTime($dc), $occasion, taxCover: $cover);
    }

    protected function dcTime(string $time): Carbon
    {
        return Carbon::parse($time, 'America/New_York')->utc();
    }
}
