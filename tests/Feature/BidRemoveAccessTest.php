<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations\Invitations;
use App\Services\Memberships\RevokeMembership;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\TwoTenants;
use Tests\TestCase;

/**
 * A BID admin removes access in its own district (ADR 0047 step 7): merchant
 * logins and HR admins, and its own BID access while another BID admin
 * remains. Never employees, other BID admins or another district's people.
 */
class BidRemoveAccessTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SeedsOnAFixedDate, TwoTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();
    }

    private function membershipOf(string $tenant, Role $role): OrganizationMembership
    {
        return OrganizationMembership::where('user_id', $this->tenantUser($tenant, $role)->id)->where('role', $role->value)->sole();
    }

    private function refusal(OrganizationMembership $m, User $by): ?string
    {
        try {
            app(RevokeMembership::class)->revoke($m, $by, 'Left the program');

            return null;
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    public function test_a_bid_admin_removes_merchant_logins_and_hr_admins_in_its_district(): void
    {
        $a = $this->tenantUser('A', Role::BidAdmin);
        foreach ([Role::Merchant, Role::EmployerAdmin] as $role) {
            $m = $this->membershipOf('A', $role);
            $this->assertTrue(RevokeMembership::mayRemove($m, $a), $role->value);
            $this->assertNull($this->refusal($m, $a), $role->value);
            $this->assertSame($a->id, $m->fresh()->revoked_by_user_id);
            $this->assertSame('Left the program', $m->fresh()->revoke_reason);
        }
    }

    public function test_a_bid_admin_cant_remove_employees_another_bid_admin_or_another_districts_people(): void
    {
        $a = $this->tenantUser('A', Role::BidAdmin);
        $second = User::factory()->role(Role::BidAdmin)->create();
        $secondRow = OrganizationMembership::ensure($second, Role::BidAdmin, $this->tenants['A']['district']);

        $refused = [
            'employee' => $this->membershipOf('A', Role::Employee),
            'another BID admin' => $secondRow,
            'district B merchant' => $this->membershipOf('B', Role::Merchant),
            'district B HR admin' => $this->membershipOf('B', Role::EmployerAdmin),
            'district B BID admin' => $this->membershipOf('B', Role::BidAdmin),
        ];
        foreach ($refused as $what => $m) {
            $this->assertFalse(RevokeMembership::mayRemove($m, $a), $what);
            $this->assertSame(RevokeMembership::NOT_ALLOWED, $this->refusal($m, $a), $what);
            $this->assertTrue($m->fresh()->isActive(), $what);
        }
    }

    public function test_the_last_bid_admin_cant_remove_their_own_access_but_can_once_another_exists(): void
    {
        $a = $this->tenantUser('A', Role::BidAdmin);
        $own = $this->membershipOf('A', Role::BidAdmin);
        $this->assertSame(RevokeMembership::OWN_LAST_DISTRICT_ADMIN, $this->refusal($own, $a));
        $this->assertTrue($own->fresh()->isActive());

        OrganizationMembership::ensure(User::factory()->role(Role::BidAdmin)->create(), Role::BidAdmin, $this->tenants['A']['district']);
        $this->assertNull($this->refusal($own, $a));
        $this->assertFalse($own->fresh()->isActive());
    }

    public function test_the_platform_admin_removes_a_bid_admin_and_their_open_invites_end(): void
    {
        $a = $this->tenantUser('A', Role::BidAdmin);
        $shop = Merchant::inDistrict($this->tenants['A']['district'])->approvedAndLive()->whereNull('user_id')->orderBy('id')->firstOrFail();
        $made = app(Invitations::class)->create($a, $shop, Role::Merchant, 'shop.owner@example.test')['invitation'];
        $hr = app(Invitations::class)->create($a, $this->tenants['A']['employer'], Role::EmployerAdmin, 'hr.two@example.test')['invitation'];
        $otherDistrict = app(Invitations::class)->create($this->signIn(Role::PlatformAdmin), $this->tenants['B']['employer'], Role::EmployerAdmin, 'b.two@example.test')['invitation'];

        $platform = $this->signIn(Role::PlatformAdmin);
        $this->assertNull($this->refusal($this->membershipOf('A', Role::BidAdmin), $platform));

        $this->assertNotNull($made->fresh()->revoked_at);
        $this->assertNotNull($hr->fresh()->revoked_at);
        $this->assertTrue($otherDistrict->fresh()->isOpen(), 'Not one of theirs');
    }
}
