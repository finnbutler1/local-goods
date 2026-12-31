<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditAllocation;
use App\Models\Employee;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\EmployeeLeaving;
use App\Services\Payroll\PayrollCorrections;
use App\Services\Payroll\PayrollNumbers;
use App\Services\Payroll\PayrollYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesPayrollGifts;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\TestCase;

/** payroll-numbers:purge (ADR 0065): a former employee's number stays until December 31 of the year after they left. */
class PurgePayrollNumbersTest extends TestCase
{
    use MakesPayrollGifts, PlacesMerchantsInTheDistrict, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo($this->dcTime('2026-01-01 00:30'));
        $this->makePayrollEmployer();
    }

    private function numbered(string $name, string $number, bool $login = false): Employee
    {
        $person = $this->person($name);
        if ($login) {
            $user = User::factory()->withoutMembership()->role(Role::Employee)->create();
            $person->forceFill(['user_id' => $user->id])->save();
            OrganizationMembership::ensure($user, Role::Employee, $this->employer);
        }
        app(PayrollNumbers::class)->set($this->employer, $person, $number, $this->hr);

        return $person->fresh();
    }

    private function purge(bool $dryRun = false): string
    {
        Artisan::call('payroll-numbers:purge', $dryRun ? ['--dry-run' => true] : []);

        return trim(Artisan::output());
    }

    /** @return list<string|null> */
    private function numbers(Employee ...$people): array
    {
        return array_map(fn (Employee $p) => $p->fresh()->payroll_number, $people);
    }

    public function test_it_clears_on_january_1_dc_time_two_years_on_and_only_for_people_who_left(): void
    {
        [$first, $last, $next, $here] = [$this->numbered('First Day', 'SECRET-1'), $this->numbered('Last Day', 'SECRET-2'), $this->numbered('Next Year', 'SECRET-3'), $this->numbered('Still Here', 'SECRET-4')];
        $gift = $this->gift($first);
        app(PayrollCorrections::class)->givenByMistake($this->employer, $gift, $this->hr);
        $leaving = app(EmployeeLeaving::class);
        $leaving->left($first, $this->hr);
        $this->travelTo($this->dcTime('2026-12-31 23:59'));
        $leaving->left($last, $this->hr);
        $this->travelTo($this->dcTime('2027-01-01 00:00'));
        $leaving->left($next, $this->hr);

        $this->travelTo($this->dcTime('2027-12-31 23:59'));
        $this->assertSame('Deleted 0 payroll number(s) of former employees.', $this->purge());

        $this->travelTo($this->dcTime('2028-01-01 00:00'));
        $before = DB::table('employees')->orderBy('id')->get();
        $this->assertSame('Would delete 2 payroll number(s) of former employees.', $this->purge(true));
        $this->assertEquals($before, DB::table('employees')->orderBy('id')->get(), 'A dry run writes nothing');
        $said = $this->purge();
        $this->assertSame('Deleted 2 payroll number(s) of former employees.', $said, 'Only a count: no number, no person');
        $this->assertSame([null, null, 'SECRET-3', 'SECRET-4'], $this->numbers($first, $last, $next, $here));
        $this->assertSame('Deleted 0 payroll number(s) of former employees.', $this->purge());

        // The gift, its correction and the year's totals stay.
        $this->assertSame([1, 5000], [$gift->fresh()->employer->creditAllocations()->count(), (new PayrollYear($this->employer, 2026))->people[$first->id]['credits']]);
        $this->assertDatabaseCount('payroll_corrections', 1);
    }

    public function test_removed_access_counts_as_leaving_and_coming_back_keeps_the_number(): void
    {
        [$removed, $back, $returned] = [$this->numbered('Access Removed', 'N-1', true), $this->numbered('Came Back', 'N-2', true), $this->numbered('Returned Wallet', 'N-3', true)];
        $end = fn (Employee $p) => OrganizationMembership::where('user_id', $p->user_id)->update(['revoked_at' => now()]);
        $end($removed);
        $end($back);
        app(EmployeeLeaving::class)->left($returned, $this->hr);
        $this->travelTo($this->dcTime('2027-05-01 12:00'));
        OrganizationMembership::where('user_id', $back->user_id)->update(['revoked_at' => null]);
        app(EmployeeLeaving::class)->back($returned, $this->hr);
        $this->travelTo($this->dcTime('2028-01-01 00:00'));
        $this->assertSame('Deleted 1 payroll number(s) of former employees.', $this->purge());
        $this->assertSame([null, 'N-2', 'N-3'], $this->numbers($removed, $back, $returned));
    }

    /** memberships:purge may delete a removed membership first, and with it the date. */
    public function test_with_no_date_left_a_recent_gift_keeps_the_number(): void
    {
        [$recent, $none] = [$this->numbered('Recent Gift', 'N-1', true), $this->numbered('No Gift', 'N-2', true)];
        $this->gift($recent);
        OrganizationMembership::whereIn('user_id', [$recent->user_id, $none->user_id])->delete();
        $this->travelTo($this->dcTime('2027-06-01 12:00'));
        $this->assertSame(1, app(PayrollNumbers::class)->clearOld());
        $this->assertSame(['N-1', null], $this->numbers($recent, $none));
        $this->travelTo($this->dcTime('2028-01-01 00:00'));
        $this->purge();
        $this->assertSame([null], $this->numbers($recent));
        $this->assertSame(1, CreditAllocation::count());
    }
}
