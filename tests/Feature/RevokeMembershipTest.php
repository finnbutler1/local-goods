<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Memberships\RevokeMembership;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * The platform admin removes a membership (ADR 0047 step 5): reason,
 * "are you sure?", revoked_at / revoked_by_user_id / revoke_reason set,
 * never deleted; the login loses that access on its next request.
 */
class RevokeMembershipTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SeedsOnAFixedDate;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->admin = $this->signIn(Role::PlatformAdmin);
    }

    private function employeeLogin(): array
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => 'Remove Me Person']);
        $employee = Employee::create(['employer_id' => Employer::orderBy('id')->value('id'), 'display_name' => 'Remove Me Person', 'user_id' => $user->id]);

        return [$user, OrganizationMembership::ensure($user, Role::Employee, $employee->employer)];
    }

    private function remove(OrganizationMembership $m, array $data = [])
    {
        return $this->actingAs($this->admin)->post(route('admin.memberships.revoke', $m),
            $data + ['reason' => 'Left the company (fake test reason).', 'confirmed' => Confirmations::REMOVE_MEMBERSHIP]);
    }

    public function test_accounts_lists_memberships_with_a_remove_link_and_the_page_asks_for_a_reason(): void
    {
        [$user, $m] = $this->employeeLogin();

        $this->get('/admin/accounts')->assertOk()->assertSee('Employee at '.Employer::orderBy('id')->value('name'), false)
            ->assertSee(route('admin.memberships.edit', $m), false);
        $this->get(route('admin.memberships.edit', $m))->assertOk()->assertSee('Remove Access')
            ->assertSee("Short and factual. Don't include sensitive personal details.")
            ->assertSee('data-confirm="'.Confirmations::removeMembership($m)->dialogId().'"', false);
    }

    public function test_removing_asks_first_then_records_who_when_and_why_and_ends_access(): void
    {
        [$user, $m] = $this->employeeLogin();

        // No confirmation: the "are you sure?" page, nothing changes.
        $this->actingAs($this->admin)->post(route('admin.memberships.revoke', $m), ['reason' => 'Left the company (fake test reason).'])
            ->assertOk()->assertSee("Remove Remove Me Person's access as Employee");
        $this->assertTrue($m->fresh()->isActive());

        $this->post(route('admin.memberships.revoke', $m), [])->assertSessionHasErrors('reason');
        $this->assertTrue($m->fresh()->isActive());

        $this->remove($m)->assertRedirect(route('admin.accounts'))->assertSessionHas('status', fn ($s) => str_contains($s, 'Removed Remove Me Person'));
        $m->refresh();
        $this->assertNotNull($m->revoked_at);
        $this->assertSame($this->admin->id, $m->revoked_by_user_id);
        $this->assertSame('Left the company (fake test reason).', $m->revoke_reason);
        $this->assertNotNull(OrganizationMembership::find($m->id), 'Never deleted');

        // The login's next request: signed out (it was the only one).
        $this->actingAs($user)->get('/employee')->assertForbidden()->assertSee('Your access has ended');
        $this->assertGuest();

        // Once removed, it can't be removed again.
        $this->remove($m)->assertRedirect(route('admin.memberships.edit', $m))->assertSessionHas('error', RevokeMembership::ALREADY_REMOVED);
    }

    public function test_the_person_sees_the_removal_and_its_reason_on_what_we_store(): void
    {
        [$user, $m] = $this->employeeLogin();
        // Keep the login in with a second membership, then remove the first.
        $hr = OrganizationMembership::create(['user_id' => $user->id, 'organization_type' => 'employer',
            'organization_id' => Employer::orderBy('id')->value('id'), 'role' => Role::EmployerAdmin]);
        $this->remove($m);

        $page = $this->actingAs($user)->withSession(['membership_id' => $hr->id])->get('/account/data')->assertOk();
        $page->assertSee('Removed')->assertSee('Left the company (fake test reason).');
    }

    public function test_guards_own_last_platform_access_demo_logins_and_other_roles(): void
    {
        $own = $this->admin->memberships()->sole();
        $this->remove($own)->assertSessionHas('error', RevokeMembership::OWN_LAST_PLATFORM);
        $this->assertTrue($own->fresh()->isActive());

        foreach (['platform_admin', 'bid_admin', 'employer_admin', 'employee', 'merchant'] as $role) {
            config(["demo.accounts.{$role}.password" => 'fake-demo-password-not-a-real-one']);
        }
        (new DemoAccountSeeder)->run();
        $demo = User::where('email', config('demo.accounts.employee.email'))->firstOrFail()->memberships()->firstOrFail();
        $this->remove($demo)->assertSessionHas('error', RevokeMembership::SHARED_DEMO_LOGIN);
        $this->assertTrue($demo->fresh()->isActive());

        [, $m] = $this->employeeLogin();
        $bid = $this->signIn(Role::BidAdmin);
        $this->actingAs($bid)->post(route('admin.memberships.revoke', $m), ['reason' => 'x x x', 'confirmed' => Confirmations::REMOVE_MEMBERSHIP])->assertForbidden();
        $judge = User::factory()->role(Role::Judge)->create();
        $this->actingAs($judge)->post(route('admin.memberships.revoke', $m), ['reason' => 'x x x', 'confirmed' => Confirmations::REMOVE_MEMBERSHIP])->assertForbidden();
        $this->assertTrue($m->fresh()->isActive());
    }
}
