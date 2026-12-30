<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Enums\Role;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\EmployeeLeaving;
use App\Services\Memberships\RevokeMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\TestCase;

class CountLockedOutCreditsTest extends TestCase
{
    use PlacesMerchantsInTheDistrict, RefreshDatabase;

    public function test_it_counts_only_people_who_cannot_reach_their_credits_and_writes_nothing(): void
    {
        $employer = Employer::create(['name' => 'Example Employer', 'monthly_allowance_cents' => 15000, 'staff_count' => 10, 'district_id' => $this->inTheDistrict()['district_id']]);
        app(CreditLedger::class)->purchase($employer, 100000, 'EXAMPLE-1');
        $admin = User::factory()->role(Role::PlatformAdmin)->create();
        $hr = User::factory()->role(Role::EmployerAdmin)->create();

        // Removed with credits; removed with none; left with a login; left without one; still here.
        foreach (['removed', 'removed-empty', 'left', 'never', 'here'] as $who) {
            $login = $who === 'never' ? null : User::factory()->role(Role::Employee)->withoutMembership()->create();
            $person = Employee::forceCreate(['employer_id' => $employer->id, 'display_name' => "Test Person {$who}", 'user_id' => $login?->id]);
            $membership = $login ? OrganizationMembership::ensure($login, Role::Employee, $employer) : null;
            $who === 'removed-empty' || app(CreditLedger::class)->allocateMany($employer, [$person], 5000, Occasion::Monthly);
            str_starts_with($who, 'removed') && app(RevokeMembership::class)->revoke($membership, $admin, 'Example reason.');
            in_array($who, ['left', 'never'], true) && app(EmployeeLeaving::class)->left($person, $hr);
        }

        $writes = 0;
        DB::listen(function ($q) use (&$writes) {
            $writes += preg_match('/^(insert|update|delete)/i', $q->sql);
        });
        $this->assertSame(0, Artisan::call('credits:count-locked-out'));
        $this->assertSame('People whose access was removed and who still have credits: 1', trim(Artisan::output()), 'One number and nothing else');
        $this->assertSame(0, $writes);
    }
}
