<?php

namespace Tests\Feature;

use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Models\District;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Districts\MerchantApplications;
use App\Services\Employers\EmployerApplications;
use App\Services\Invitations\Invitations;
use App\Services\ReviewerLinks;
use App\Support\LegacyColumns;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\FakesDcAddresses;
use Tests\Concerns\MakesApplications;
use Tests\Concerns\MakesEmployerApplications;
use Tests\Concerns\MakesInvitations;
use Tests\TestCase;

/**
 * Retiring users.role, employers.bid_id and merchants.bid_id (ADR 0047
 * step 11): this release must also run after part B has dropped them, so
 * that uploading the part A zip is the first recovery step for part B.
 * Here the three columns are dropped from the test database, and every place
 * that makes a login or an organization still works.
 */
class LegacyColumnsGoneTest extends TestCase
{
    use DuringJudging;
    use FakesDcAddresses;
    use MakesApplications;
    use MakesEmployerApplications;
    use MakesInvitations;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeDcAddresses();
        $this->seed(DatabaseSeeder::class);
        $this->dropTheColumns();
    }

    protected function tearDown(): void
    {
        LegacyColumns::forget();
        parent::tearDown();
        // Dropping a column commits at once on MySQL (no transaction undoes it), and SQLite rebuilt
        // tables: the next test migrates a fresh database instead of reusing this one.
        RefreshDatabaseState::$migrated = false;
    }

    private function dropTheColumns(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite drops a column by rebuilding the table; other tables point at it. Checked at commit instead.
            DB::statement('PRAGMA defer_foreign_keys = ON');
        }
        Schema::table('users', fn ($table) => $table->dropIndex(['role']));
        Schema::table('users', fn ($table) => $table->dropColumn('role'));
        foreach (['employers', 'merchants'] as $table) {
            Schema::table($table, fn ($t) => $t->dropForeign(['bid_id']));
            Schema::table($table, fn ($t) => $t->dropColumn('bid_id'));
        }
        LegacyColumns::forget();
        $this->assertFalse(Schema::hasColumn('users', 'role'));
        $this->assertSame([], LegacyColumns::rollbackRole(Role::Judge));
    }

    public function test_a_new_reviewer_is_read_only_and_signs_in(): void
    {
        [$judge, $link] = app(ReviewerLinks::class)->invite('Casey Example', 'casey@inbox.test', ReviewerType::ContestJudge);

        $this->assertTrue($judge->fresh()->isReadOnly());
        $this->assertSame($judge->id, app(ReviewerLinks::class)->userFor(substr($link, strpos($link, '#') + 1))?->id);
    }

    public function test_the_demo_logins_seed_and_link(): void
    {
        foreach (['platform_admin', 'bid_admin', 'employer_admin', 'employee', 'merchant'] as $role) {
            config(["demo.accounts.{$role}.password" => 'fake-demo-password-not-a-real-one']);
        }
        $this->artisan('demo:seed-accounts')->assertSuccessful();
        $this->artisan('demo:seed-accounts')->assertSuccessful();

        $this->assertSame(1, User::reviewers()->count(), 'The public judge, once');
        foreach (['platform_admin', 'bid_admin', 'employer_admin', 'employee', 'merchant'] as $role) {
            $user = User::where('email', config("demo.accounts.{$role}.email"))->sole();
            $this->assertSame($role, $user->accountType()?->value);
        }
        $this->artisan('memberships:audit')->assertSuccessful();
    }

    public function test_an_invite_makes_a_login_with_its_membership(): void
    {
        $made = $this->makeInvite($this->hrAdmin(), Role::EmployerAdmin, 'new.hr@inbox.test');

        $membership = app(Invitations::class)->accept($made['invitation'], null, ['name' => 'Noor Example', 'password' => 'a-long-test-password']);

        $this->assertSame(Role::EmployerAdmin, $membership->role);
        $this->assertFalse($membership->user->isReadOnly());
    }

    public function test_a_shop_goes_live_with_its_login(): void
    {
        $this->eligibilityReply();
        $user = app(MerchantApplications::class)->startOnboarding($this->approved());

        $this->assertTrue($user->memberships()->where('role', Role::Merchant->value)->exists());
        $merchant = Merchant::where('user_id', $user->id)->sole();
        $this->assertSame(District::default()->id, (int) $merchant->district_id);
    }

    public function test_an_employer_application_is_approved(): void
    {
        $district = $this->realDistrict();
        [$application] = $this->submitEmployerApplication($district);

        $made = app(EmployerApplications::class)->approve($application, $this->platformAdmin(), 'A real employer in the district.');

        $this->assertSame($district->id, (int) $made['employer']->district_id);
        $this->assertSame(1, Employer::where('district_id', $district->id)->count());
        $this->assertSame(0, OrganizationMembership::where('organization_type', 'employer')->where('organization_id', $made['employer']->id)->count(), 'Only the invite, until it is accepted');
        $this->assertSame(0, DB::table('users')->whereNotIn('id', OrganizationMembership::pluck('user_id'))->where('is_reviewer', false)->count());
    }
}
