<?php

namespace Tests\Feature;

use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * admin:change-email (ADR 0047 step 10) moves the platform admin's own login
 * to a real inbox: dry run unless --apply, email only, never a demo,
 * sandbox or reserved address, never prints an address.
 */
class ChangePlatformAdminEmailTest extends TestCase
{
    use RefreshDatabase;

    private const OLD = 'riley.chen@example.com';

    private const NEW = 'finn.real@inbox.test';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->role(Role::PlatformAdmin)->create(['email' => self::OLD, 'email_verified_at' => now()]);
    }

    public function test_dry_run_writes_nothing_and_names_no_address(): void
    {
        $this->artisan('admin:change-email', ['from' => self::OLD, 'to' => self::NEW])
            ->expectsOutput('Dry run: would change the email address of platform admin login #'.$this->admin->id.'. Nothing was written. Add --apply to make the change.')
            ->doesntExpectOutputToContain('inbox.test')->doesntExpectOutputToContain('example.com')
            ->assertSuccessful();

        $this->assertSame(self::OLD, $this->admin->fresh()->email);
    }

    public function test_apply_changes_only_the_email_and_clears_a_reset_link(): void
    {
        DB::table('password_reset_tokens')->insert(['email' => self::OLD, 'token' => 'scrambled-fake', 'created_at' => now()]);
        $before = collect($this->admin->fresh()->getAttributes())->except(['email', 'email_verified_at'])->all();
        Log::spy();

        $this->artisan('admin:change-email', ['from' => self::OLD, 'to' => 'Finn.Real@Inbox.test', '--apply' => true])
            ->expectsOutput("Done: platform admin login #{$this->admin->id} has its new email address.")
            ->expectsOutputToContain('Now set PLATFORM_ADMIN_EMAIL in Beanstalk')
            ->assertSuccessful();

        $after = $this->admin->fresh();
        $this->assertSame(self::NEW, $after->email);
        $this->assertNull($after->email_verified_at, 'The new address is not confirmed yet');
        $this->assertSame($before, collect($after->getAttributes())->except(['email', 'email_verified_at'])->all(), 'Nothing else changes');
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        Log::shouldHaveReceived('info')->with('Platform admin login moved to a new email address.', ['user_id' => $this->admin->id])->once();
    }

    public static function refusals(): array
    {
        return [
            'demo domain' => ['someone@meridianpolicygroup.com', 'demo, sandbox, retired or reserved example domain'],
            'sandbox' => ['admin@sandbox.invalid', 'demo, sandbox, retired or reserved example domain'],
            'reserved example' => ['someone@example.org', 'demo, sandbox, retired or reserved example domain'],
            'same address' => [self::OLD, 'the same as the current one'],
            'not an address' => ['not-an-email', 'give two email addresses'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_it_refuses_an_address_that_cant_receive_email(string $to, string $says): void
    {
        $this->artisan('admin:change-email', ['from' => self::OLD, 'to' => $to, '--apply' => true])->expectsOutputToContain($says)->assertFailed();
        $this->assertSame(self::OLD, $this->admin->fresh()->email);
    }

    public function test_it_refuses_a_taken_address_a_shared_login_and_anything_but_the_platform_admin(): void
    {
        User::factory()->create(['email' => self::NEW]);
        $this->artisan('admin:change-email', ['from' => self::OLD, 'to' => self::NEW, '--apply' => true])->expectsOutputToContain('another account already uses')->assertFailed();

        config(['demo.accounts.merchant.email' => 'shared.shop@inbox.test']);
        $this->artisan('admin:change-email', ['from' => self::OLD, 'to' => 'shared.shop@inbox.test', '--apply' => true])->expectsOutputToContain('shared demo login')->assertFailed();

        $hr = User::factory()->role(Role::EmployerAdmin)->create(['email' => 'hr.person@inbox.test']);
        $this->artisan('admin:change-email', ['from' => $hr->email, 'to' => 'other@inbox.test', '--apply' => true])->expectsOutputToContain('no platform admin login')->assertFailed();

        $judge = User::factory()->create(['role' => Role::Judge, 'reviewer_type' => ReviewerType::ContestJudge, 'email' => 'judge.person@inbox.test']);
        $this->artisan('admin:change-email', ['from' => $judge->email, 'to' => 'other@inbox.test', '--apply' => true])->expectsOutputToContain('no platform admin login')->assertFailed();

        $this->artisan('admin:change-email', ['from' => 'RILEY.CHEN@example.com ', 'to' => 'other@inbox.test'])->assertSuccessful();   // typed in another case: same login
        $this->assertSame(self::OLD, $this->admin->fresh()->email);
    }
}
