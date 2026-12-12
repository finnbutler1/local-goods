<?php

namespace Tests\Feature;

use App\Console\Commands\RetentionPreview;
use App\Enums\Role;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Memberships\MembershipRetention;
use App\Support\CurrentOrganization;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * memberships:purge (ADR 0047 step 5, §6): a removed membership is deleted
 * 12 months after removal, or 7 years if it touched money; an active one
 * never. Counts only, at the exact cutoffs.
 */
class MembershipRetentionTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate;

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->now = Carbon::parse('2030-06-15 12:00:00');
        $this->travelTo($this->now);
    }

    private function removedAt(OrganizationMembership $m, Carbon $when): OrganizationMembership
    {
        $m->forceFill(['revoked_at' => $when, 'revoke_reason' => 'Left the organization (fake test reason).'])->save();

        return $m;
    }

    /** A platform admin login that never made a money step: 12 months. */
    private function plainMembership(): OrganizationMembership
    {
        $user = User::factory()->role(Role::PlatformAdmin)->create(['email' => 'purge-plain@example.test', 'name' => 'Purge Plain Person']);

        return $user->memberships()->sole();
    }

    /** The seeded first employee's wallet has ledger entries: 7 years. */
    private function moneyMembership(): OrganizationMembership
    {
        $employee = Employee::orderBy('id')->first();
        $user = User::factory()->role(Role::Employee)->create(['email' => 'purge-money@example.test', 'name' => 'Purge Money Person']);
        $employee->update(['user_id' => $user->id]);

        return OrganizationMembership::ensure($user, Role::Employee, $employee->employer);
    }

    public function test_every_actor_column_is_classed_as_money_or_not(): void
    {
        $found = [];
        foreach (Schema::getTableListing() as $table) {
            $table = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
            foreach (Schema::getColumnListing($table) as $column) {
                if (str_ends_with($column, '_by_user_id')) {
                    $found[] = "{$table}.{$column}";
                }
            }
        }
        sort($found);
        $classed = [...MembershipRetention::MONEY_ACTOR_COLUMNS, ...array_keys(MembershipRetention::NOT_MONEY_ACTOR_COLUMNS)];
        sort($classed);

        $this->assertSame($classed, $found, 'A new *_by_user_id column: decide whether it is money (MembershipRetention).');
    }

    public function test_what_touched_money(): void
    {
        $retention = app(MembershipRetention::class);

        $this->assertFalse($retention->touchedMoney($this->plainMembership()));
        $this->assertTrue($retention->touchedMoney($this->moneyMembership()));

        // A platform admin who decided a held payment.
        $decider = User::factory()->role(Role::PlatformAdmin)->create();
        DB::table('redemptions')->where('id', DB::table('redemptions')->min('id'))->update(['reviewed_by_user_id' => $decider->id]);
        $this->assertTrue($retention->touchedMoney($decider->memberships()->sole()));

        // HR admin of an employer that bought credits; the merchant login of a shop with sales.
        $hr = User::factory()->role(Role::EmployerAdmin)->create();
        $this->assertTrue($retention->touchedMoney($hr->memberships()->sole()));
        $shopOwner = User::factory()->role(Role::Merchant)->create();
        $shop = DB::table('redemptions')->value('merchant_id');
        $this->assertTrue($retention->touchedMoney(OrganizationMembership::ensure($shopOwner, Role::Merchant, Merchant::find($shop))));
    }

    public function test_twelve_months_at_the_exact_cutoff(): void
    {
        $kept = $this->removedAt($this->plainMembership(), $this->now->copy()->subMonths(12));
        $gone = $this->removedAt(OrganizationMembership::ensure(User::factory()->role(Role::BidAdmin)->withoutMembership()->create(), Role::BidAdmin,
            CurrentOrganization::demoDistrict()), $this->now->copy()->subMonths(12)->subSecond());

        $this->assertSame(0, Artisan::call('memberships:purge'));
        $this->assertStringContainsString('Deleted 1 removed membership older than 12 months, and 0 that touched money older than 7 years.', Artisan::output());
        $this->assertNotNull($kept->fresh());
        $this->assertNull(OrganizationMembership::find($gone->id));
    }

    public function test_seven_years_at_the_exact_cutoff_for_money(): void
    {
        $m = $this->removedAt($this->moneyMembership(), $this->now->copy()->subYears(2));
        Artisan::call('memberships:purge');
        $this->assertNotNull($m->fresh(), 'Two years: kept, it touched money');

        $this->removedAt($m, $this->now->copy()->subYears(7));
        Artisan::call('memberships:purge');
        $this->assertNotNull($m->fresh(), 'Exactly 7 years: kept');

        $this->removedAt($m, $this->now->copy()->subYears(7)->subSecond());
        Artisan::call('memberships:purge');
        $this->assertStringContainsString('and 1 that touched money older than 7 years.', Artisan::output());
        $this->assertNull(OrganizationMembership::find($m->id));
    }

    public function test_active_memberships_are_never_touched_and_a_dry_run_writes_nothing(): void
    {
        $active = OrganizationMembership::query()->whereNull('revoked_at')->count();
        DB::table('organization_memberships')->update(['created_at' => $this->now->copy()->subYears(20)]);
        $old = $this->removedAt($this->plainMembership(), $this->now->copy()->subYears(3));

        $this->assertSame(0, Artisan::call('memberships:purge', ['--dry-run' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('Would delete 1 removed membership', $output);
        $this->assertNotNull($old->fresh());
        foreach (['purge-plain@example.test', 'Purge Plain Person', 'fake test reason'] as $private) {
            $this->assertStringNotContainsString($private, $output);
        }

        Artisan::call('memberships:purge');
        $this->assertNull(OrganizationMembership::find($old->id));
        $this->assertSame($active, OrganizationMembership::whereNull('revoked_at')->count(), 'Active ones stay');
    }

    public function test_it_runs_daily_with_the_other_purges(): void
    {
        $this->assertContains('memberships:purge', RetentionPreview::DAILY_PURGES);
        Artisan::call('retention:preview');
        $this->assertStringContainsString('removed membership', Artisan::output());
    }
}
