<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AdminAuditEvent;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\DemoResetter;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesSandboxes;
use Tests\TestCase;

/** The admin audit log's writer (ADR 0056): what a line holds, what it refuses, and that lines are only added. */
class AuditLogTest extends TestCase
{
    use RefreshDatabase;
    use UsesSandboxes;

    public function test_a_line_says_who_what_when_and_about_which_record(): void
    {
        $this->seed(DatabaseSeeder::class);
        $by = $this->signIn(Role::PlatformAdmin);
        $payment = Redemption::orderBy('id')->firstOrFail();

        DB::transaction(fn () => AuditLog::record(AuditAction::PaymentApproved, $by, $payment, ['amount_cents' => 1250]));

        $line = AdminAuditEvent::where('subject_type', 'redemption')->sole();
        $this->assertSame([AuditAction::PaymentApproved, 'person', $by->id, Role::PlatformAdmin, 'redemption', $payment->id, $payment->merchant->district_id, ['amount_cents' => 1250]],
            [$line->action, $line->actor_kind, $line->actor_user_id, $line->actor_role, $line->subject_type, $line->subject_id, $line->district_id, $line->details]);
        $this->assertEqualsWithDelta(now()->timestamp, $line->occurred_at->timestamp, 2);
    }

    public function test_a_command_and_the_deploy_have_no_person_on_them(): void
    {
        foreach ([AdminAuditEvent::COMMAND, AdminAuditEvent::DEPLOY] as $by) {
            AuditLog::record(AuditAction::TwoStepOff, $by);
        }

        $this->assertSame([['command', null, null], ['deploy', null, null]],
            AdminAuditEvent::orderBy('id')->get()->map(fn ($l) => [$l->actor_kind, $l->actor_user_id, $l->actor_role])->all());
        $this->expectException(LogicException::class);
        AuditLog::record(AuditAction::TwoStepOff, 'someone');
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function refusedDetails(): array
    {
        return [
            'a field the action does not have' => [['reason' => 'x']],
            'an email address' => [['how' => 'someone@inbox.test']],
            'typed text' => [['how' => 'Because they asked']],
            'a link' => [['how' => 'https://example.test/a#1.b']],
            'a long code' => [['how' => str_repeat('a', 33)]],
            'a Stripe id in capitals' => [['how' => 'pi_3Fake']],
            'a list' => [['how' => ['a']]],
        ];
    }

    #[DataProvider('refusedDetails')]
    public function test_it_takes_only_the_details_an_action_allows(array $details): void
    {
        try {
            AuditLog::record(AuditAction::PasswordChanged, AdminAuditEvent::COMMAND, null, $details);
            $this->fail('It was written');
        } catch (LogicException) {
            $this->assertSame(0, AdminAuditEvent::count());
        }
    }

    public function test_no_action_has_room_for_a_secret_or_a_person(): void
    {
        foreach (AuditAction::cases() as $action) {
            $this->assertLessThanOrEqual(48, strlen($action->value));
            $this->assertArrayHasKey($action->group(), AuditAction::GROUPS);
            $this->assertNotSame('', $action->label());
            foreach ($action->fields() as $field) {
                $this->assertDoesNotMatchRegularExpression('/password|secret|token|code|key|email|name|link$|ip|card|reason|note|stripe/', $field, $action->value);
            }
        }
        $this->assertSame([], array_filter(Schema::getColumnListing('admin_audit_events'), fn ($c) => preg_match('/email|name|ip|token|reason/', $c)));
    }

    public function test_a_money_line_must_share_the_changes_transaction(): void
    {
        $this->expectExceptionMessage('same transaction');
        AuditLog::record(AuditAction::MoneySwept, AdminAuditEvent::COMMAND, null, ['amount_cents' => 1]);
    }

    public function test_if_a_money_line_cant_be_saved_the_change_isnt_either(): void
    {
        $user = User::factory()->create(['name' => 'Before']);
        AdminAuditEvent::creating(fn () => throw new \RuntimeException('disk full'));
        try {
            DB::transaction(function () use ($user) {
                $user->update(['name' => 'After']);
                AuditLog::record(AuditAction::MerchantFeeChanged, $user);
            });
            $this->fail('It was saved');
        } catch (\RuntimeException) {
            $this->assertSame('Before', $user->fresh()->name);
        } finally {
            AdminAuditEvent::flushEventListeners();
            AdminAuditEvent::clearBootedModels();
        }
    }

    public function test_a_sign_in_line_that_cant_be_saved_is_reported_and_stops_nobody(): void
    {
        Exceptions::fake();
        AdminAuditEvent::creating(fn () => throw new \RuntimeException('disk full'));
        try {
            AuditLog::record(AuditAction::SignedIn, User::factory()->create());
        } finally {
            AdminAuditEvent::flushEventListeners();
            AdminAuditEvent::clearBootedModels();
        }

        Exceptions::assertReported(\RuntimeException::class);
        $this->assertSame(0, AdminAuditEvent::count());
    }

    public function test_a_line_is_never_edited_or_deleted(): void
    {
        AuditLog::record(AuditAction::TwoStepOff, AdminAuditEvent::COMMAND);
        $line = AdminAuditEvent::sole();
        foreach ([fn () => $line->update(['action' => AuditAction::TwoStepOn]), fn () => $line->delete()] as $change) {
            try {
                $change();
                $this->fail('The log was changed');
            } catch (LogicException) {
                $this->assertSame(AuditAction::TwoStepOff, AdminAuditEvent::sole()->action);
            }
        }
    }

    /** Model hooks don't see a query-builder update, so the code itself is read: who may even name the log. */
    public function test_only_the_writer_the_page_and_the_purge_touch_the_log(): void
    {
        $may = ['Models/AdminAuditEvent.php', 'Services/Audit/AuditLog.php', 'Http/Controllers/Admin/AuditLogController.php', 'Console/Commands/PurgeAuditLog.php'];
        $found = collect(File::allFiles(app_path()))
            ->filter(fn ($f) => preg_match('/admin_audit_events|AdminAuditEvent::(?!COMMAND|DEPLOY|VISITOR|PERSON)|new AdminAuditEvent/', $f->getContents()))
            ->map->getRelativePathname()->sort()->values()->all();

        $this->assertSame([], array_values(array_diff($found, $may)));
        $this->assertNotContains('admin_audit_events', DemoResetter::DEMO_TABLES);
    }

    public function test_nothing_is_written_for_a_sandbox(): void
    {
        $this->setUpSandboxes();
        $this->startSandbox();
        $this->sandboxGet(route('employer.payroll.csv'))->assertOk();
        $this->assertSame(0, AdminAuditEvent::count());
    }
}
