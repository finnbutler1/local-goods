<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AdminAuditEvent;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\AuditLineText;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\DuringJudging;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/** The Audit Log page and its yearly purge (ADR 0056). */
class AuditLogPageTest extends TestCase
{
    use DuringJudging;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->admin = User::factory()->role(Role::PlatformAdmin)->create(['name' => 'Pat Example', 'email' => 'pat@inbox.test']);
        $this->actingAs($this->admin);
    }

    private function shown(array $filters = []): array
    {
        preg_match_all('/data-audit-line="([a-z_]+)"/', $this->get(route('admin.audit-log', $filters))->assertOk()->getContent(), $m);

        return $m[1];
    }

    private function add(AuditAction $action, User|string $by, string $at, $about = null, array $details = []): void
    {
        $this->travelTo($at);
        DB::transaction(fn () => AuditLog::record($action, $by, $about, $details));
        $this->travelBack();
    }

    public function test_it_says_who_did_what_and_when_without_names_or_emails(): void
    {
        $payment = Redemption::orderBy('id')->firstOrFail();
        $this->add(AuditAction::PaymentDenied, $this->admin, '2026-12-28 17:05 UTC', $payment, ['amount_cents' => 1250, 'returned_to' => 'employer']);
        $this->add(AuditAction::TwoStepOff, AdminAuditEvent::COMMAND, '2026-12-28 18:00 UTC', $this->admin, ['platform_admin' => true]);

        $page = $this->get(route('admin.audit-log'))->assertOk()
            ->assertSee('Denied a held payment')->assertSee('Dec 28, 2026 12:05 PM')->assertSee('P.E. · account #'.$this->admin->id.' (Platform admin)')
            ->assertSee('Payment #'.$payment->id)->assertSee('amount: $12.50; credit back to: employer')
            ->assertSee('A command on the server')->assertSee('platform admin: yes');
        $this->assertStringNotContainsString('pat@inbox.test', $page->getContent());
        $main = preg_replace('/.*<main/s', '', $page->getContent());
        $this->assertStringNotContainsString('Pat Example', $main);
        $this->assertSame([], AccessibilityAudit::problems($page->getContent()));
    }

    public function test_it_filters_by_person_kind_and_dc_days(): void
    {
        AdminAuditEvent::query()->toBase()->delete();
        $other = User::factory()->role(Role::BidAdmin)->create();
        $this->add(AuditAction::SignedIn, $other, '2026-12-20 04:30 UTC', $other);   // Dec 19, 11:30 PM in DC
        $this->add(AuditAction::SignedIn, $this->admin, '2026-12-20 05:30 UTC', $this->admin);
        $this->add(AuditAction::AccessRemoved, $this->admin, '2026-12-22 12:00 UTC');
        $this->add(AuditAction::TwoStepOff, AdminAuditEvent::COMMAND, '2026-12-23 12:00 UTC', $other);

        $this->assertSame(['two_step_off', 'access_removed', 'signed_in', 'signed_in'], $this->shown());
        $this->assertSame(['access_removed', 'signed_in'], $this->shown(['person' => $this->admin->id]));
        $this->assertSame(['two_step_off', 'signed_in'], $this->shown(['person' => $other->id]), 'What was done to their account too');
        $this->assertSame(['access_removed'], $this->shown(['kind' => 'access']));
        $this->assertSame(['signed_in'], $this->shown(['to' => '2026-12-19']));
        $this->assertSame(['access_removed', 'signed_in'], $this->shown(['from' => '2026-12-20', 'to' => '2026-12-22']));
        $this->get(route('admin.audit-log', ['person' => 999999]))->assertSee('Nothing matches that filter.');
        $this->get(route('admin.audit-log', ['from' => 'nonsense']))->assertSessionHasErrors('from');
    }

    public function test_it_shows_fifty_at_a_time(): void
    {
        for ($i = 0; $i < 51; $i++) {
            AuditLog::record(AuditAction::SignedIn, $this->admin, $this->admin);
        }
        $this->assertCount(50, $this->shown());
        $this->get(route('admin.audit-log'))->assertSee('Older')->assertDontSee('>Newer<', false);
        $this->get(route('admin.audit-log', ['page' => 2]))->assertSee('Newer');
    }

    public function test_every_action_and_detail_can_be_shown(): void
    {
        foreach (AuditAction::cases() as $action) {
            $text = AuditLineText::details(new AdminAuditEvent(['action' => $action, 'details' => array_fill_keys($action->fields(), 5)]));
            $this->assertStringNotContainsString('_', $text, $action->value);
        }
    }

    public function test_only_a_real_platform_admin_can_open_it(): void
    {
        foreach ([Role::BidAdmin, Role::EmployerAdmin, Role::Merchant, Role::Employee, Role::Judge] as $role) {
            $this->signIn($role);
            $this->get(route('admin.audit-log'))->assertForbidden();
        }
        config(['demo.accounts.bid_admin.email' => $this->admin->email]);
        $this->assertFalse(Gate::forUser($this->admin)->allows('see-audit-log'), 'Never a shared demo login');
        auth()->logout();
        $this->get(route('admin.audit-log'))->assertRedirect(route('login'));
    }

    public function test_the_purge_takes_only_old_sign_ins_and_downloads(): void
    {
        AdminAuditEvent::query()->toBase()->delete();
        $this->travelTo('2028-01-10 12:00');
        foreach (AuditAction::cases() as $action) {
            foreach ([13, 11] as $months) {
                AdminAuditEvent::create(['occurred_at' => now()->subMonths($months), 'action' => $action, 'actor_kind' => 'command']);
            }
        }
        $all = AdminAuditEvent::count();
        $this->artisan('audit-log:purge', ['--dry-run' => true])->expectsOutputToContain('Would delete 4 audit log line(s)')->assertSuccessful();
        $this->assertSame($all, AdminAuditEvent::count());
        $this->artisan('audit-log:purge')->expectsOutputToContain('Deleted 4')->assertSuccessful();

        $gone = array_values(array_filter(AuditAction::cases(), fn ($a) => AdminAuditEvent::where('action', $a)->count() === 1));
        $this->assertSame([AuditAction::SignedIn, AuditAction::SignedOut, AuditAction::SignInFailed, AuditAction::Downloaded], $gone);
        $this->travelTo('2040-01-10 12:00');
        $this->artisan('audit-log:purge');
        $this->assertSame(($all / 2 - 4) * 2, AdminAuditEvent::count(), 'No command deletes the rest');
    }
}
