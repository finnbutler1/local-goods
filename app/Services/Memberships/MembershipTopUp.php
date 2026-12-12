<?php

namespace App\Services\Memberships;

use App\Enums\Role;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The bridge that keeps anyone from being locked out when every role page
 * starts needing a membership (ADR 0047 step 5). For each login with a role
 * and no membership row of that role at all (active or removed), it works out
 * the membership the step-1 backfill would have given:
 *
 * - platform admin: the platform;
 * - BID admin: the district, only when exactly one district exists;
 * - HR admin: the employer, only when exactly one employer exists;
 * - employee: the employer of the login's employee record;
 * - merchant: the login's merchant record.
 *
 * It only adds rows, never revives a removed one and never touches judges.
 * If any login can't be decided, nothing is written at all.
 *
 * Temporary: once invites create memberships (step 6), memberships come only
 * from invites or an admin, and the predeploy hook stops calling it
 * (TenantIsolationTest::KNOWN_MEMBERSHIP_GAPS).
 */
class MembershipTopUp
{
    /**
     * @return array{add: list<array{0: User, 1: Role, 2: ?Model}>, undecided: array<string, int>}
     */
    public function plan(): array
    {
        $add = [];
        $undecided = [];
        $districts = District::query()->orderBy('id')->limit(2)->get();
        $employers = Employer::query()->orderBy('id')->limit(2)->get();

        $users = User::query()->whereIn('role', array_keys(OrganizationMembership::TYPE_OF_ROLE))->orderBy('id')->get();
        foreach ($users as $user) {
            $role = $user->role;
            if (OrganizationMembership::where('user_id', $user->id)->where('role', $role->value)->exists()) {
                continue;
            }

            $organizations = match ($role) {
                Role::PlatformAdmin => [null],
                Role::BidAdmin => $districts->count() === 1 ? [$districts->first()] : [],
                Role::EmployerAdmin => $employers->count() === 1 ? [$employers->first()] : [],
                Role::Employee => Employee::where('user_id', $user->id)->orderBy('id')->get()
                    ->map(fn (Employee $e) => Employer::find($e->employer_id))->filter()->unique('id')->values()->all(),
                Role::Merchant => Merchant::where('user_id', $user->id)->orderBy('id')->get()->all(),
                default => [],
            };

            if ($organizations === []) {
                $undecided[$role->value] = ($undecided[$role->value] ?? 0) + 1;

                continue;
            }
            foreach ($organizations as $organization) {
                $add[] = [$user, $role, $organization];
            }
        }

        return ['add' => $add, 'undecided' => $undecided];
    }

    /**
     * Adds every planned row in one transaction, or none when any login is
     * undecided. Returns the plan that was used.
     *
     * @return array{add: list<array{0: User, 1: Role, 2: ?Model}>, undecided: array<string, int>}
     */
    public function apply(): array
    {
        return DB::transaction(function () {
            $plan = $this->plan();
            if ($plan['undecided'] === []) {
                foreach ($plan['add'] as [$user, $role, $organization]) {
                    OrganizationMembership::ensure($user, $role, $organization);
                }
            }

            return $plan;
        });
    }
}
