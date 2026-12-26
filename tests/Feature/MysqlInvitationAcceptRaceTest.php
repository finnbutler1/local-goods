<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Invitation;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations\InvitationNotValid;
use App\Services\Invitations\Invitations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\OnlyOnMysql;
use Tests\Concerns\MakesInvitations;
use Tests\TestCase;

/**
 * Two accepts of one invite at the same moment (ADR 0047 step 6). The
 * single-use rule is a conditional UPDATE: on MySQL the second waits for the
 * first's row lock, then re-reads the row, sees accepted_at set and changes
 * nothing, so it gets InvitationNotValid and its own new account is rolled
 * back. Runs only in the MySQL CI job (and the local mysql@8.4 run).
 */
#[OnlyOnMysql]
class MysqlInvitationAcceptRaceTest extends TestCase
{
    use DatabaseMigrations, MakesInvitations;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Row locking is only checked against MySQL.');
        }

        $this->seed(DatabaseSeeder::class);
        config(['database.connections.mysql_other' => config('database.connections.mysql')]);
    }

    protected function tearDown(): void
    {
        DB::purge('mysql_other');
        parent::tearDown();
    }

    public function test_only_one_of_two_accepts_wins(): void
    {
        $made = $this->makeInvite($this->hrAdmin(), Role::EmployerAdmin, 'race@example.test');
        $id = $made['invitation']->id;

        // The other connection is mid-accept: it has used the invite but not committed yet.
        $other = DB::connection('mysql_other');
        $other->beginTransaction();
        $this->assertSame(1, $other->table('invitations')->where('id', $id)->whereNull('accepted_at')->whereNull('revoked_at')
            ->whereNotNull('token_hash')->where('expires_at', '>', now())
            ->update(['accepted_at' => now(), 'token_hash' => null, 'updated_at' => now()]));

        // This one waits for that row, and gives up after a second.
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            app(Invitations::class)->accept(Invitation::findOrFail($id), null, ['name' => 'Second Racer', 'password' => 'a-long-fake-password']);
            $this->fail('The second accept should have waited for the row lock.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Lock wait timeout', $e->getMessage());
        }
        $this->assertFalse(User::where('email', 'race@example.test')->exists(), 'Its new account was rolled back');

        // The first commits; the second, tried again, changes nothing.
        $other->commit();
        $this->expectException(InvitationNotValid::class);
        try {
            app(Invitations::class)->accept(Invitation::findOrFail($id), null, ['name' => 'Second Racer', 'password' => 'a-long-fake-password']);
        } finally {
            $this->assertFalse(User::where('email', 'race@example.test')->exists());
            $this->assertSame(0, OrganizationMembership::whereNotNull('invitation_id')->count());
        }
    }
}
