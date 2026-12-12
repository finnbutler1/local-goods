<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations\Invitations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesInvitations;
use Tests\TestCase;

/**
 * invitations:purge (ADR 0047 step 6): an unused invite goes 30 days after
 * it expired or was revoked, to the second; a used one stays while its
 * membership exists. Counts only, never an email.
 */
class PurgeInvitationsTest extends TestCase
{
    use MakesInvitations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo(now()->startOfMinute());
    }

    public function test_unused_invites_go_30_days_after_expiry_at_the_exact_cutoff(): void
    {
        $hr = $this->hrAdmin();
        $justIn = $this->makeInvite($hr, Role::EmployerAdmin, 'just.in@example.test')['invitation'];
        $justOut = $this->makeInvite($hr, Role::EmployerAdmin, 'just.out@example.test')['invitation'];
        $cutoff = now()->subDays(30);
        Invitation::whereKey($justIn->id)->update(['expires_at' => $cutoff->copy()->addSecond()]);
        Invitation::whereKey($justOut->id)->update(['expires_at' => $cutoff->copy()->subSecond()]);

        Artisan::call('invitations:purge', ['--dry-run' => true]);
        $this->assertStringContainsString('Would delete 1 unused invitation more than 30 days past expiry or revocation, and 0 used invitations', Artisan::output());
        $this->assertSame(2, Invitation::count(), 'A dry run deletes nothing');

        Artisan::call('invitations:purge');
        $output = Artisan::output();
        $this->assertStringContainsString('Deleted 1 unused invitation', $output);
        $this->assertStringNotContainsString('@example.test', $output);
        $this->assertNotNull($justIn->fresh());
        $this->assertNull($justOut->fresh());
    }

    public function test_revoked_invites_go_30_days_after_revocation(): void
    {
        $hr = $this->hrAdmin();
        $made = $this->makeInvite($hr, Role::EmployerAdmin, 'revoked@example.test')['invitation'];
        app(Invitations::class)->revoke($made, $hr);

        $this->travel(30)->days();
        Artisan::call('invitations:purge');
        $this->assertNotNull($made->fresh(), 'Exactly 30 days: kept');
        $this->travel(1)->seconds();
        Artisan::call('invitations:purge');
        $this->assertNull($made->fresh());
    }

    public function test_a_used_invite_stays_while_its_membership_exists(): void
    {
        $hr = $this->hrAdmin();
        $made = $this->makeInvite($hr, Role::EmployerAdmin, 'used@example.test')['invitation'];
        $user = User::factory()->withoutMembership()->create(['email' => 'used@example.test']);
        $m = app(Invitations::class)->accept($made, $user);

        $this->travel(5)->years();
        Artisan::call('invitations:purge');
        $this->assertNotNull($made->fresh());

        DB::table('organization_memberships')->where('id', $m->id)->delete();   // as memberships:purge does
        Artisan::call('invitations:purge');
        $this->assertNull($made->fresh());
        $this->assertSame(0, OrganizationMembership::where('id', $m->id)->count());
    }
}
