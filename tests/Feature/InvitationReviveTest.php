<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations\Invitations;
use App\Services\Memberships\RevokeMembership;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesInvitations;
use Tests\TestCase;

/**
 * Removed, then invited again (ADR 0047 step 6, Finn's decision): accepting
 * revives the one membership row, and each removal it reverses is copied
 * onto that invitation first, so two cycles keep both removals, shown on
 * What We Store About You.
 */
class InvitationReviveTest extends TestCase
{
    use MakesInvitations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_two_remove_and_reinvite_cycles_keep_both_removals(): void
    {
        $hr = $this->hrAdmin();
        $row = $this->rosterRow();
        $first = $this->makeInvite($hr, Role::Employee, 'cycler@example.test', $row)['invitation'];
        $person = User::factory()->role(Role::Employee)->withoutMembership()->create(['email' => 'cycler@example.test', 'name' => 'Cyd Lerner']);
        $m = app(Invitations::class)->accept($first, $person);

        $this->travel(1)->days();
        app(RevokeMembership::class)->revoke($m, $hr, 'First leave');
        $this->travel(1)->days();
        $second = app(Invitations::class)->create($hr, $this->firstEmployer(), Role::Employee, 'cycler@example.test', $row->fresh())['invitation'];
        $this->assertSame($m->id, app(Invitations::class)->accept($second, $person)->id, 'The same row is revived');

        $this->travel(1)->days();
        app(RevokeMembership::class)->revoke($m->fresh(), $hr, 'Second leave');
        $this->travel(1)->days();
        $third = app(Invitations::class)->create($hr, $this->firstEmployer(), Role::Employee, 'cycler@example.test', $row->fresh())['invitation'];
        app(Invitations::class)->accept($third, $person);

        $m->refresh();
        $this->assertTrue($m->isActive());
        $this->assertSame($third->id, $m->invitation_id);
        $this->assertSame(1, OrganizationMembership::where('user_id', $person->id)->count());

        $history = Invitation::whereNotNull('previous_revoked_at')->orderBy('id')->get();
        $this->assertSame(['First leave', 'Second leave'], $history->pluck('previous_revoke_reason')->all());
        $this->assertSame([$hr->id, $hr->id], $history->pluck('previous_revoked_by_user_id')->all());
        $this->assertSame([$m->id, $m->id], $history->pluck('restored_membership_id')->all());
        $this->assertSame($person->id, $row->fresh()->user_id);

        $this->actingAs($person);
        $page = $this->get(route('account.data'))->assertOk()
            ->assertSee('Access removed, then restored by an invite')
            ->assertSee('First leave')->assertSee('Second leave')
            ->assertSee('restored on', false)->assertSee('You joined with an invite from');
        $this->assertSame(2, substr_count($page->getContent(), 'by invite.'));
    }

    public function test_invites_you_sent_are_on_your_data_page(): void
    {
        $hr = $this->hrAdmin();
        $this->makeInvite($hr, Role::EmployerAdmin, 'pending.one@example.test');
        $this->get(route('account.data'))->assertOk()->assertSee('Invites you sent')->assertSee('pending.one@example.test');
    }
}
