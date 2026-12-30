<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Memberships\RevokeMembership;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesInvitations;
use Tests\TestCase;

/**
 * An HR admin removes access in their own employer (ADR 0047 step 6):
 * reason, "are you sure?", RevokeMembership. Never their own last HR admin
 * access, never anyone elsewhere, and the wallet and ledger stay as they are.
 */
class EmployerRemoveAccessTest extends TestCase
{
    use MakesInvitations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_removing_an_employees_access_keeps_their_wallet_and_history(): void
    {
        $employee = $this->signIn(Role::Employee);
        $wallet = $employee->employee()->firstOrFail();
        $m = OrganizationMembership::where('user_id', $employee->id)->sole();
        $ledger = CreditLedgerEntry::where('employee_id', $wallet->id)->orderBy('id')->get()->toArray();
        $balance = $wallet->balanceCents();
        $hr = $this->hrAdmin();

        $this->get(route('employer.people'))->assertOk()->assertSee($wallet->publicLabel())->assertDontSee($wallet->display_name);
        $this->get(route('employer.memberships.edit', $m))->assertOk()
            ->assertSee("They won't be able to reach credits you already gave them");
        $this->post(route('employer.memberships.revoke', $m), ['reason' => 'Left the company'])->assertOk()->assertSee('Remove access');
        $this->assertTrue($m->fresh()->isActive(), 'Nothing changes before "are you sure?"');

        $this->post(route('employer.memberships.revoke', $m), ['reason' => 'Left the company', 'confirmed' => Confirmations::REMOVE_MEMBERSHIP])
            ->assertRedirect(route('employer.people').'#with-access');
        $m->refresh();
        $this->assertNotNull($m->revoked_at);
        $this->assertSame($hr->id, $m->revoked_by_user_id);
        $this->assertSame('Left the company', $m->revoke_reason);
        $this->assertSame($employee->id, $wallet->fresh()->user_id, 'The wallet stays linked');
        $this->assertSame($ledger, CreditLedgerEntry::where('employee_id', $wallet->id)->orderBy('id')->get()->toArray());
        $this->assertSame($balance, $wallet->fresh()->balanceCents());

        // Give credits still lists them, marked, and refuses them (EmployeeLeavingTest).
        $this->get(route('employer.dashboard'))->assertOk()->assertSee($wallet->publicLabel())->assertSee('data-no-access', false);
    }

    public function test_a_reason_is_required(): void
    {
        $this->signIn(Role::Employee);
        $m = OrganizationMembership::where('role', Role::Employee->value)->firstOrFail();
        $this->hrAdmin();
        $this->post(route('employer.memberships.revoke', $m), ['reason' => 'x', 'confirmed' => Confirmations::REMOVE_MEMBERSHIP])
            ->assertSessionHasErrors('reason');
        $this->assertTrue($m->fresh()->isActive());
    }

    public function test_an_hr_admin_cant_remove_their_own_last_hr_admin_access_but_can_with_another(): void
    {
        $hr = $this->hrAdmin();
        $own = OrganizationMembership::where('user_id', $hr->id)->sole();

        $this->post(route('employer.memberships.revoke', $own), ['reason' => 'Testing myself', 'confirmed' => Confirmations::REMOVE_MEMBERSHIP])
            ->assertRedirect(route('employer.memberships.edit', $own))->assertSessionHas('error', RevokeMembership::OWN_LAST_EMPLOYER_ADMIN);
        $this->assertTrue($own->fresh()->isActive());

        $second = User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create();
        $theirs = OrganizationMembership::ensure($second, Role::EmployerAdmin, $this->firstEmployer());
        $this->post(route('employer.memberships.revoke', $own), ['reason' => 'Handing over', 'confirmed' => Confirmations::REMOVE_MEMBERSHIP])
            ->assertRedirect();
        $this->assertFalse($own->fresh()->isActive());
        $this->assertTrue($theirs->fresh()->isActive());
    }

    public function test_removing_an_hr_admin_revokes_the_invites_they_made(): void
    {
        $hr = $this->hrAdmin();
        $second = User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create();
        $theirs = OrganizationMembership::ensure($second, Role::EmployerAdmin, $this->firstEmployer());
        $this->actingAs($second);
        $made = $this->makeInvite($second, Role::EmployerAdmin, 'their.invite@example.test');

        $this->actingAs($hr);
        $this->post(route('employer.memberships.revoke', $theirs), ['reason' => 'Left the company', 'confirmed' => Confirmations::REMOVE_MEMBERSHIP])
            ->assertRedirect();
        $this->assertNotNull($made['invitation']->fresh()->revoked_at);
        $this->assertNull($made['invitation']->fresh()->token_hash);
    }

    public function test_only_employee_and_hr_admin_memberships_of_this_employer(): void
    {
        $merchant = $this->signIn(Role::Merchant);
        $merchantMembership = OrganizationMembership::where('user_id', $merchant->id)->sole();
        $this->hrAdmin();
        $this->get(route('employer.memberships.edit', $merchantMembership))->assertNotFound();
        $this->post(route('employer.memberships.revoke', $merchantMembership), ['reason' => 'Nope', 'confirmed' => Confirmations::REMOVE_MEMBERSHIP])->assertNotFound();
        $this->assertTrue($merchantMembership->fresh()->isActive());
    }

    public function test_a_shared_demo_login_cant_remove_anyone_on_the_live_site(): void
    {
        $this->signIn(Role::Employee);
        $m = OrganizationMembership::where('role', Role::Employee->value)->firstOrFail();
        $hr = $this->hrAdmin();
        config(['demo.accounts.employer_admin.email' => $hr->email]);
        $this->post(route('employer.memberships.revoke', $m), ['reason' => 'Left', 'confirmed' => Confirmations::REMOVE_MEMBERSHIP])->assertForbidden();
        $this->assertTrue($m->fresh()->isActive());
        $this->assertSame(0, Invitation::count());
    }
}
