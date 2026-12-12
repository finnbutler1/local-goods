<?php

namespace Tests\Feature;

use App\Console\Commands\TopUpMemberships;
use App\Enums\Role;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\TwoTenants;
use Tests\TestCase;

/**
 * memberships:top-up (ADR 0047 step 5) keeps anyone from being locked out
 * when every role page needs a membership: it adds the membership the step-1
 * backfill would have given, only where a login has none of its role, never
 * revives a removed one, and changes nothing when any login can't be decided.
 * memberships:audit counts, read-only. Both print counts only.
 */
class MembershipTopUpTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate, TwoTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
    }

    /** @return array<string, User> one login of each role, none with a membership */
    private function bareLogins(): array
    {
        $employer = Employer::orderBy('id')->first();
        $employee = User::factory()->withoutMembership()->role(Role::Employee)->create(['name' => 'Topup Employee Person', 'email' => 'topup-employee@example.test']);
        Employee::create(['employer_id' => $employer->id, 'display_name' => 'Topup Employee Person', 'user_id' => $employee->id]);
        $merchant = User::factory()->withoutMembership()->role(Role::Merchant)->create(['name' => 'Topup Merchant Person', 'email' => 'topup-merchant@example.test']);
        Merchant::whereNull('user_id')->orderBy('id')->first()->update(['user_id' => $merchant->id]);

        return [
            'platform_admin' => User::factory()->withoutMembership()->role(Role::PlatformAdmin)->create(['name' => 'Topup Platform Person', 'email' => 'topup-platform@example.test']),
            'bid_admin' => User::factory()->withoutMembership()->role(Role::BidAdmin)->create(['name' => 'Topup Bid Person', 'email' => 'topup-bid@example.test']),
            'employer_admin' => User::factory()->withoutMembership()->role(Role::EmployerAdmin)->create(['name' => 'Topup Hr Person', 'email' => 'topup-hr@example.test']),
            'employee' => $employee,
            'merchant' => $merchant,
        ];
    }

    public function test_it_adds_each_role_its_membership_once_and_prints_counts_only(): void
    {
        $logins = $this->bareLogins();
        $judge = User::factory()->withoutMembership()->role(Role::Judge)->create();
        $before = OrganizationMembership::count();

        Artisan::call('memberships:top-up');
        $this->assertSame($before, OrganizationMembership::count(), 'A dry run writes nothing');
        $this->assertStringContainsString('Would add 1 platform_admin membership.', Artisan::output());

        $this->assertSame(0, Artisan::call('memberships:top-up', ['--apply' => true]));
        $output = Artisan::output();
        $this->assertSame($before + 5, OrganizationMembership::count());
        foreach ($logins as $role => $user) {
            $this->assertStringContainsString("Added 1 {$role} membership.", $output);
            $this->assertStringNotContainsString($user->email, $output);
            $this->assertStringNotContainsString($user->name, $output);
            $this->assertSame(1, $user->memberships()->active()->where('role', $role)->count(), $role);
        }
        $this->assertNull($logins['platform_admin']->memberships()->first()->organization_id);
        $this->assertSame(Employer::orderBy('id')->first()->id, $logins['employee']->memberships()->first()->organization_id);
        $this->assertSame($logins['merchant']->merchant->id, $logins['merchant']->memberships()->first()->organization_id);
        $this->assertSame(0, $judge->memberships()->count(), 'Judges get none');

        // Idempotent: a second run adds nothing.
        Artisan::call('memberships:top-up', ['--apply' => true]);
        $this->assertStringContainsString('Every login already has its membership. '.TopUpMemberships::NOTHING_CHANGED, Artisan::output());
        $this->assertSame($before + 5, OrganizationMembership::count());
    }

    public function test_a_removed_membership_is_never_revived_or_replaced(): void
    {
        $user = User::factory()->withoutMembership()->role(Role::PlatformAdmin)->create();
        $m = OrganizationMembership::ensure($user, Role::PlatformAdmin, null);
        $m->forceFill(['revoked_at' => now()])->save();

        Artisan::call('memberships:top-up', ['--apply' => true]);

        $this->assertSame(1, $user->memberships()->count());
        $this->assertNotNull($m->fresh()->revoked_at);
    }

    public function test_it_changes_nothing_when_any_login_cannot_be_decided(): void
    {
        $this->buildTwoTenants();   // a second district and employer: an HR admin can't be placed for sure
        $logins = $this->bareLogins();
        $orphan = User::factory()->withoutMembership()->role(Role::Employee)->create();   // no employee record
        $before = OrganizationMembership::count();

        $this->assertSame(1, Artisan::call('memberships:top-up', ['--apply' => true]));
        $output = Artisan::output();

        $this->assertSame($before, OrganizationMembership::count(), 'Not even the platform admin was added');
        $this->assertStringContainsString("Can't decide the membership for 1 bid_admin login.", $output);
        $this->assertStringContainsString("Can't decide the membership for 1 employer_admin login.", $output);
        $this->assertStringContainsString("Can't decide the membership for 1 employee login.", $output);
        $this->assertStringContainsString(TopUpMemberships::NOTHING_CHANGED, $output);
        $this->assertStringNotContainsString($orphan->email, $output);
        $this->assertSame(0, $logins['platform_admin']->memberships()->count());
    }

    public function test_the_audit_counts_logins_without_an_active_membership_and_writes_nothing(): void
    {
        $this->assertSame(0, Artisan::call('memberships:audit'));
        $this->assertStringContainsString('Every login has an active membership for its role.', Artisan::output());

        $logins = $this->bareLogins();
        $removed = User::factory()->withoutMembership()->role(Role::PlatformAdmin)->create(['email' => 'topup-removed@example.test']);
        OrganizationMembership::ensure($removed, Role::PlatformAdmin, null)->forceFill(['revoked_at' => now()])->save();
        $before = OrganizationMembership::count();

        $this->assertSame(1, Artisan::call('memberships:audit'));
        $output = Artisan::output();

        $this->assertSame($before, OrganizationMembership::count());
        $this->assertMatchesRegularExpression('/platform_admin\s*\|\s*\d+\s*\|\s*2\s*\|/', $output);
        $this->assertMatchesRegularExpression('/judge\s*\|\s*\d+\s*\|\s*no membership needed/', $output);
        $this->assertStringContainsString('6 logins have no active membership for their role.', $output);
        foreach ([...$logins, $removed] as $user) {
            $this->assertStringNotContainsString($user->email, $output);
            $this->assertStringNotContainsString($user->name, $output);
        }
    }
}
