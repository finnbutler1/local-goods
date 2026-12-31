<?php

namespace Tests\Feature;

use App\Enums\AlertKind;
use App\Enums\AuditAction;
use App\Enums\EmailSendStatus;
use App\Enums\Role;
use App\Mail\AlertEmail;
use App\Models\AdminAuditEvent;
use App\Models\AlertProblem;
use App\Models\AlertSend;
use App\Models\AppError;
use App\Models\CreditLedgerEntry;
use App\Models\EmailSend;
use App\Models\Merchant;
use App\Models\MoneyCheck;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\SolvencyCheckRun;
use App\Models\StripeEvent;
use App\Models\User;
use App\Services\Alerts\AlertFile;
use App\Services\Alerts\AlertProblems;
use App\Services\Alerts\AlertSender;
use App\Services\Alerts\AlertState;
use App\Services\Alerts\DailySummary;
use App\Services\Alerts\ErrorCounts;
use App\Services\Alerts\ServerHealth;
use App\Services\Audit\AuditLog;
use App\Services\Email\Outbox;
use App\Services\Payments\OpenShortfalls;
use App\Services\Solvency\SolvencyCheck;
use App\Support\DatabaseRights;
use App\Support\StripeMode;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SendsEmail;
use Tests\Concerns\UsesAlertFile;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * Alerts (ADR 0055): one email when a problem starts, one when it is fixed,
 * one summary a day, no false alarm after a deploy or restart, no limit on
 * money or outages, and nothing personal in any of it.
 */
class AlertsTest extends TestCase
{
    use MakesCorrections;
    use MakesDashboardRefunds;
    use MakesStripeChanges;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use SendsEmail;
    use UsesAlertFile;
    use UsesFakeStripe;

    private const TO = 'alerts.owner@inbox.test';

    private ?User $someone = null;

    /** @var array{disk: int, memory: int} */
    private array $server = ['disk' => 40, 'memory' => 50];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->withoutSeededCorrections();
        $this->fakeStripe();
        $this->newEmployer();
        $this->useAlertFile();
        $this->emailOn();
        config(['alerts.email' => self::TO]);
        $this->mock(ServerHealth::class, function ($m) {
            $m->shouldReceive('diskPercent')->andReturnUsing(fn () => $this->server['disk']);
            $m->shouldReceive('memoryPercent')->andReturnUsing(fn () => $this->server['memory']);
        });
        Redemption::where('status', Redemption::STATUS_UNDER_REVIEW)->update(['status' => Redemption::STATUS_REJECTED]);
        // 3:00 PM in DC, with today's summary gone and a good Daily Check behind us.
        $this->at('2026-10-27 15:00');
        AlertState::set(AlertState::RUNNING_SINCE, CarbonImmutable::now()->subWeek());
        AlertState::set(AlertState::LAST_RUN, CarbonImmutable::now()->subMinutes(5));
        $this->summarySent();
        $this->dailyCheck(MoneyCheck::STATUS_PASSED);
    }

    private function at(string $dc): void
    {
        $this->travelTo(CarbonImmutable::parse($dc, 'America/New_York')->utc());
    }

    private function summarySent(): void
    {
        $key = 'summary:'.now('America/New_York')->toDateString();
        AlertSend::insertOrIgnore([['key' => $key, 'kind' => 'summary', 'status' => 'sent', 'attempted_at' => now(), 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]]);
    }

    private function dailyCheck(string $status, bool $whole = true): MoneyCheck
    {
        return MoneyCheck::updateOrCreate(['ran_on' => now('America/New_York')->toDateString()], ['status' => $status, 'attempts' => 1, 'fully_checked' => $whole, 'mismatch_count' => 0,
            'started_at' => now(), 'finished_at' => $status === MoneyCheck::STATUS_ERROR ? null : now()]);
    }

    private function check(int $minutesLater = 0): void
    {
        $this->travel($minutesLater)->minutes();
        $this->artisan('alerts:check')->assertSuccessful();
    }

    /** Runs every five minutes, as the scheduler does. */
    private function runFor(int $minutes): void
    {
        for ($i = 0; $i < $minutes; $i += 5) {
            $this->check(5);
        }
    }

    /** @return list<string> subjects of every alert email so far */
    private function subjects(): array
    {
        return $this->mails()->map(fn (AlertEmail $m) => $m->envelope()->subject)->all();
    }

    /** @return Collection<int, AlertEmail> */
    private function mails(): Collection
    {
        return Mail::sent(AlertEmail::class)->each(fn (AlertEmail $m) => $this->assertTrue($m->hasTo(self::TO)));
    }

    private function text(AlertEmail $m): string
    {
        return html_entity_decode(strip_tags($m->render()));
    }

    private function errors(int $times, string $place = 'TypeError at app/Support/Example.php:42', ?string $route = 'employer.dashboard'): void
    {
        for ($i = 0; $i < $times; $i++) {
            AlertFile::write(AlertFile::APP_ERROR, $place, $route);
        }
    }

    public function test_nothing_wrong_sends_nothing_and_never_touches_the_ledger_or_stripe(): void
    {
        $before = [CreditLedgerEntry::count(), Redemption::count(), $this->stripe->transfers];
        $this->runFor(30);
        $this->assertSame([], $this->subjects());
        $this->assertSame(0, AlertProblem::count());
        $this->assertSame($before, [CreditLedgerEntry::count(), Redemption::count(), $this->stripe->transfers]);
    }

    public function test_one_email_at_the_start_and_one_when_fixed(): void
    {
        $this->server['disk'] = 90;
        $this->runFor(60);
        $this->assertSame(['Urgent: the server\'s disk is nearly full'], $this->subjects());
        $this->assertStringContainsString('What to do:', $this->text($this->mails()[0]));

        $this->server['disk'] = 40;
        $this->runFor(30);
        $this->assertCount(1, $this->subjects(), 'Not until it has stayed clear for 30 minutes');
        $this->runFor(30);
        $this->assertSame(['Urgent: the server\'s disk is nearly full', 'Fixed: the server\'s disk is nearly full'], $this->subjects());

        // Back again later: a new problem, a new email.
        $this->server['disk'] = 95;
        $this->check(5);
        $this->assertCount(3, $this->subjects());
        $this->assertSame(2, AlertProblem::count());
    }

    public function test_a_problem_that_comes_and_goes_is_one_problem(): void
    {
        foreach ([90, 40, 90, 40, 90, 40] as $disk) {
            $this->server['disk'] = $disk;
            $this->runFor(20);
        }
        $this->assertCount(1, $this->subjects());
        $this->assertSame(1, AlertProblem::count());
    }

    public function test_problems_found_together_share_an_email(): void
    {
        $this->server['disk'] = 90;
        $this->failedLedgerCheck();
        $this->check();
        $this->assertSame(['Urgent: 2 problems'], $this->subjects());
    }

    public static function kinds(): array
    {
        return collect(AlertKind::cases())->mapWithKeys(fn ($k) => [$k->value => [$k]])->all();
    }

    /** Every kind, for real: made to happen, found, and worded with a next step. */
    #[DataProvider('kinds')]
    public function test_each_kind_is_found_and_says_what_to_do(AlertKind $kind): void
    {
        match ($kind) {
            AlertKind::PaymentsBlocked => $this->blockPayments(),
            AlertKind::DailyCheckFailed => $this->dailyCheck(MoneyCheck::STATUS_FAILED),
            AlertKind::DailyCheckMissing => MoneyCheck::query()->update(['finished_at' => now()->subHours(26), 'created_at' => now()->subDays(3)]),
            AlertKind::LedgerCheckFailed => $this->failedLedgerCheck(),
            AlertKind::OpenShortfall => $this->makeShortfall(),
            AlertKind::MoneyNeedsAPerson => AlertFile::logged('Stripe made a second transfer for money already sent; a person must check'),
            AlertKind::ShopToConfirm => Merchant::orderBy('id')->firstOrFail()->forceFill(['confirmation_needed_at' => now()])->save(),
            AlertKind::WebhookFailing => AlertFile::webhook(AlertFile::STRIPE_UNREADABLE),
            AlertKind::StripeMessageStuck => AlertFile::clash('evt_example_stuck'),
            AlertKind::FraudCheckDown => $this->lastChecks('fallback', 'fallback', 'fallback'),
            AlertKind::DatabaseNotEncrypted => config(['database.tls_off' => true]),
            AlertKind::DatabaseLoginTooStrong => $this->backOnTheStrongLogin(),
            AlertKind::DiskFull => $this->server['disk'] = 86,
            AlertKind::MemoryFull => $this->highMemory(),
            AlertKind::AppError => $this->errors(5),
            AlertKind::AdminTwoStepOff => $this->audited(AuditAction::TwoStepOff, ['platform_admin' => true]),
            AlertKind::AdminNewRecoveryCodes => $this->audited(AuditAction::RecoveryCodesMade, ['platform_admin' => true]),
            AlertKind::AdminAdded => $this->audited(AuditAction::PlatformAdminAdded),
        };
        $this->check();

        // A shortfall is also money the ledger is short of, so its own check fails with it.
        $this->assertSame($kind === AlertKind::OpenShortfall ? [AlertKind::LedgerCheckFailed, $kind] : [$kind], AlertProblem::open()->orderBy('id')->get()->pluck('kind')->all());
        $text = $this->text($this->mails()->sole());
        $this->assertStringContainsString($kind->explanation(), $text);
        $this->assertStringContainsString('What to do: '.$kind->whatToDo(), $text);
        $this->assertStringContainsString(route($kind->routeName()), $text);
    }

    private function audited(AuditAction $action, array $details = []): void
    {
        $this->someone ??= User::factory()->role(Role::Employee)->create();
        DB::transaction(fn () => AuditLog::record($action, AdminAuditEvent::COMMAND, $this->someone, $details));
    }

    // --- A platform admin's sign-in and access (ADR 0056) ---

    /** One email, no "fixed" one, never told twice, and off the open list after a day. */
    public function test_a_change_to_a_platform_admin_is_told_once_and_leaves_the_list_after_a_day(): void
    {
        $this->audited(AuditAction::TwoStepOff, ['platform_admin' => true]);
        $this->check();
        $this->assertSame(['Urgent: a platform admin\'s two-step sign-in was turned off'], $this->subjects());
        $text = $this->text($this->mails()->sole());
        $this->assertStringContainsString('Where: Audit Log line '.AdminAuditEvent::max('id').'.', $text);
        $this->assertStringContainsString('This is the only email about this.', $text);
        $this->assertStringContainsString('If not, change your password', $text);
        $this->assertStringNotContainsString($this->someone->email, $text);

        $this->runFor(60);
        $this->assertSame(1, AlertProblem::open()->count());
        $this->later();
        $this->runFor(90);
        $this->assertSame(0, AlertProblem::open()->count());
        $this->assertCount(1, $this->subjects(), 'No "fixed" email, and never found again');
        $this->assertSame(1, AlertProblem::count());
    }

    public function test_each_change_has_its_own_line_and_other_accounts_have_none(): void
    {
        $this->audited(AuditAction::TwoStepOff, ['platform_admin' => false]);
        $this->audited(AuditAction::RecoveryCodesMade, ['platform_admin' => false]);
        $this->audited(AuditAction::TwoStepOn, ['platform_admin' => true]);
        $this->check();
        $this->assertSame([], $this->subjects());

        $this->audited(AuditAction::RecoveryCodesMade, ['platform_admin' => true]);
        $this->check(5);
        $this->audited(AuditAction::RecoveryCodesMade, ['platform_admin' => true]);
        $this->check(5);
        $this->assertSame(array_fill(0, 2, 'Urgent: new recovery codes were made for a platform admin'), $this->subjects());
    }

    /** With alert emails off for days, it waits and is sent once they are on. */
    public function test_a_change_that_could_not_be_emailed_waits(): void
    {
        config(['alerts.email' => null]);
        $this->audited(AuditAction::PlatformAdminAdded);
        $this->check();
        $this->later(3);
        $this->runFor(40);
        config(['alerts.email' => self::TO]);
        $this->check(5);
        $this->assertSame(['Urgent: a new platform admin was added'], $this->subjects());
    }

    /** Written straight into the access table, around the app: no line in the log, and still an email. */
    public function test_access_given_outside_the_app_is_told_too(): void
    {
        $known = User::factory()->role(Role::PlatformAdmin)->create();
        DB::table('admin_audit_events')->delete();
        $this->check();
        $this->assertSame([], $this->subjects(), 'Those there at the first look are known');

        $new = User::factory()->role(Role::Employee)->create();
        $row = ['organization_type' => 'platform', 'organization_id' => null, 'role' => 'platform_admin', 'created_at' => now(), 'updated_at' => now()];
        $id = DB::table('organization_memberships')->insertGetId(['user_id' => $new->id] + $row);
        $this->runFor(30);
        $this->assertSame(['Urgent: a new platform admin was added'], $this->subjects());
        $this->assertStringContainsString("account number {$new->id}, with no line in the Audit Log", $this->text($this->mails()->sole()));

        // Off the list after a day, and told again only if it is removed and comes back.
        $this->later();
        $this->runFor(45);
        $this->assertSame([1, 0], [count($this->subjects()), AlertProblem::open()->count()]);
        DB::table('organization_memberships')->where('id', $id)->update(['revoked_at' => now()]);
        $this->check(5);
        DB::table('organization_memberships')->where('id', $id)->update(['revoked_at' => null]);
        $this->check(5);
        $this->assertCount(2, $this->subjects());
        $this->assertTrue($known->fresh()->isPlatformAdmin());
    }

    /** The next day, with nothing else due. */
    private function later(int $days = 1): void
    {
        $this->travel($days)->days();
        $this->summarySent();
        $this->dailyCheck(MoneyCheck::STATUS_PASSED);
        AlertState::set(AlertState::LAST_RUN, CarbonImmutable::now());
    }

    /** The real ways, not lines written by the test: the emergency command, and access given by the app. */
    public function test_the_real_ways_reach_the_alert(): void
    {
        $user = User::factory()->role(Role::Employee)->create();
        $user->forceFill(['two_factor_secret' => encrypt('NOTAREALKEYEXAMP'), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();
        OrganizationMembership::ensure($user, Role::PlatformAdmin, null);
        $this->check();
        $this->artisan('auth:disable-two-step', ['email' => $user->email, '--apply' => true])->assertSuccessful();
        $this->check(5);
        $this->assertSame(['Urgent: a new platform admin was added', 'Urgent: a platform admin\'s two-step sign-in was turned off'], $this->subjects());
    }

    private function failedLedgerCheck(): void
    {
        SolvencyCheckRun::record(app(SolvencyCheck::class)->history(), SolvencyCheckRun::TRIGGER_STRIPE)->update(['passed' => false]);
    }

    private function blockPayments(): void
    {
        config(['services.stripe.webhook_secret' => null, 'services.stripe.secret' => null]);
        $this->assertTrue(StripeMode::blocked());
    }

    private function makeShortfall(): void
    {
        $purchase = $this->buy(10000);
        $this->give(7000);
        $this->tell($this->dashboardRefund($purchase, 10000));
        $this->assertNotSame([], OpenShortfalls::byChange());
    }

    private function highMemory(): void
    {
        $this->server['memory'] = 95;
        $this->runFor(15);
        $this->assertSame([], $this->subjects(), 'A short peak is no alarm');
        $this->travel(5)->minutes();
    }

    /** Newest last. */
    private function lastChecks(string ...$by): void
    {
        foreach (Redemption::latest('id')->limit(count($by))->pluck('id')->reverse()->values() as $i => $id) {
            DB::table('redemptions')->where('id', $id)->update(['scored_by' => $by[$i]]);
        }
        DB::table('redemptions')->whereNotIn('scored_by', array_unique($by))->update(['scored_by' => 'seed']);
    }

    public function test_the_fraud_check_is_down_after_three_and_up_again_after_one_that_finishes(): void
    {
        $this->lastChecks('claude-example', 'fallback', 'fallback');
        $this->check();
        $this->assertSame([], $this->subjects());

        $this->lastChecks('fallback', 'fallback', 'fallback');
        $this->check(5);
        $this->lastChecks('fallback', 'fallback', 'claude-example');
        $this->runFor(40);
        $this->assertSame(['Urgent: the fraud check is down', 'Fixed: the fraud check is down'], $this->subjects());
    }

    // --- Stripe messages ---

    public function test_wrong_signatures_are_urgent_only_three_in_an_hour_with_no_good_message(): void
    {
        AlertFile::webhook(AlertFile::WRONG_SIGNATURE);
        AlertFile::webhook(AlertFile::WRONG_SIGNATURE);
        $this->check();
        $this->assertSame([], $this->subjects());

        $this->goodMessage();
        AlertFile::webhook(AlertFile::WRONG_SIGNATURE);
        $this->check(5);
        $this->assertSame([], $this->subjects(), 'Good messages arrive, so the secret is right');

        $this->travel(2)->hours();
        foreach (range(1, 3) as $i) {
            AlertFile::webhook(AlertFile::WRONG_SIGNATURE);
        }
        $this->check();
        $this->assertSame(['Urgent: messages from Stripe are failing'], $this->subjects());
    }

    public function test_a_webhook_crash_is_urgent_at_once_and_fixed_only_by_a_later_good_message(): void
    {
        $this->errors(1, 'QueryException at app/Example.php:1', 'stripe.webhook');
        $this->check();
        $this->assertSame(['Urgent: messages from Stripe are failing'], $this->subjects());
        $this->runFor(120);
        $this->assertCount(1, $this->subjects(), 'Silence is not a fix');

        $this->goodMessage();
        $this->runFor(40);
        $this->assertSame('Fixed: messages from Stripe are failing', $this->subjects()[1]);
        $this->runFor(60);
        $this->assertCount(2, $this->subjects(), 'The old crash is not found again');
    }

    /** Each stuck message has its own problem: others arriving is no sign that this one was recorded. */
    public function test_a_stuck_stripe_message_is_told_at_once_and_fixed_only_when_that_message_is_recorded(): void
    {
        AlertFile::clash('evt_example_stuck');
        $this->check();
        $this->assertSame(['Urgent: a message from Stripe can\'t be recorded'], $this->subjects());
        $this->assertStringNotContainsString('evt_example_stuck', $this->mails()->sole()->render());

        $this->goodMessage();
        AlertFile::clash('evt_example_stuck');
        $this->runFor(120);
        $this->assertCount(1, $this->subjects(), 'Another message is not a fix, and the same one is told once');

        AlertFile::clash('evt_example_second');
        $this->check(5);
        $this->assertCount(2, $this->subjects(), 'A second stuck message has its own email');

        $this->goodMessage('evt_example_stuck');
        $this->runFor(40);
        $this->assertSame('Fixed: a message from Stripe can\'t be recorded', $this->subjects()[2]);
        $this->assertSame(1, AlertProblem::open()->count());
        $this->runFor(60);
        $this->assertCount(3, $this->subjects(), 'The recorded one is not found again');

        // Booked another way: a later Daily Check that read everything finds nothing wrong.
        $this->at('2026-10-28 06:00');
        $this->summarySent();
        $this->dailyCheck(MoneyCheck::STATUS_PASSED);
        AlertState::set(AlertState::LAST_RUN, CarbonImmutable::now());
        $this->runFor(40);
        $this->assertSame(0, AlertProblem::open()->count());
    }

    private function goodMessage(?string $id = null): void
    {
        StripeEvent::create(['stripe_event_id' => $id ?? 'evt_example_'.uniqid(), 'type' => 'example', 'outcome' => 'ok', 'processed_at' => now()]);
    }

    public function test_money_that_needs_a_person_is_fixed_only_by_a_later_clean_daily_check(): void
    {
        AlertFile::logged('Stripe has a second transfer for one payout; a person must check');
        $this->check();
        $this->runFor(60);
        $this->assertCount(1, $this->subjects());

        $this->at('2026-10-28 06:00');
        $this->summarySent();
        $this->dailyCheck(MoneyCheck::STATUS_PASSED);
        AlertState::set(AlertState::LAST_RUN, CarbonImmutable::now());
        $this->check();
        $this->runFor(35);
        $this->assertSame('Fixed: a person must check something in Stripe', $this->subjects()[1]);
    }

    // --- The daily limit ---

    public function test_the_limit_of_six_is_for_app_errors_only(): void
    {
        for ($i = 1; $i <= 9; $i++) {
            $this->errors(5, "TypeError at app/Example.php:{$i}");
            $this->check(5);
        }
        $this->assertCount(6, $this->subjects());
        $this->assertStringContainsString('This is the last of today\'s 6 emails about app errors.', $this->text($this->mails()[5]));
        $this->assertSame(3, AlertProblem::where('level', AlertProblem::SUMMARY_ONLY)->count());

        // Money and outages still get through, every one.
        $this->server['disk'] = 90;
        $this->check(5);
        $this->dailyCheck(MoneyCheck::STATUS_FAILED);
        $this->check(5);
        $this->lastChecks('fallback', 'fallback', 'fallback');
        $this->check(5);
        $this->blockPayments();
        $this->check(5);
        $this->assertSame(['Urgent: the server\'s disk is nearly full', 'Urgent: the Daily Check found a problem', 'Urgent: the fraud check is down', 'Urgent: payments are blocked'],
            array_values(array_filter(array_slice($this->subjects(), 6), fn ($s) => str_starts_with($s, 'Urgent'))));
    }

    public function test_many_money_emails_use_none_of_the_app_error_limit(): void
    {
        for ($i = 0; $i < 8; $i++) {
            AlertSend::create(['key' => 'example'.$i, 'kind' => AlertSend::URGENT, 'status' => 'sent', 'attempted_at' => now()]);
        }
        $this->errors(5);
        $this->check();
        $this->assertSame(['Urgent: an app error keeps happening'], $this->subjects());
    }

    public function test_four_errors_are_not_urgent_and_an_app_error_stops_rather_than_is_fixed(): void
    {
        $this->errors(4);
        $this->check();
        $this->assertSame([], $this->subjects());
        $this->errors(1);
        $this->check();
        $this->runFor(60);
        $this->assertSame(['Urgent: an app error keeps happening', 'Stopped: a repeated app error'], $this->subjects());
    }

    // --- After a deploy or restart ---

    public function test_a_gap_in_the_scheduler_gives_the_daily_check_time_to_catch_up(): void
    {
        MoneyCheck::query()->update(['created_at' => now()->subDays(3)]);
        $this->travel(30)->hours();          // the server was off; the check is really overdue now
        $this->summarySent();
        $this->assertTrue(MoneyCheck::isOverdue());
        $this->runFor(85);
        $this->assertNotContains('Urgent: the Daily Check is missing', $this->subjects());
        $this->runFor(15);
        $this->assertContains('Urgent: the Daily Check is missing', $this->subjects());
    }

    public function test_the_minutes_around_todays_check_are_no_alarm(): void
    {
        MoneyCheck::query()->update(['created_at' => now()->subDays(3)]);
        $this->travel(24)->hours();
        AlertState::set(AlertState::LAST_RUN, CarbonImmutable::now());
        $this->summarySent();
        $this->runFor(40);
        $this->assertSame([], $this->subjects());
        $this->runFor(30);
        $this->assertSame(['Urgent: the Daily Check is missing'], $this->subjects());
    }

    public function test_the_first_run_ever_is_no_alarm(): void
    {
        DB::table('alert_state')->delete();
        MoneyCheck::query()->delete();
        MoneyCheck::expectFromNow();
        $this->runFor(120);
        $this->assertSame([], $this->subjects());
    }

    // --- The summary ---

    public function test_the_summary_goes_once_from_eight_in_the_morning(): void
    {
        $this->at('2026-10-28 07:55');
        $this->dailyCheck(MoneyCheck::STATUS_PASSED);
        $this->check();
        $this->assertSame([], $this->subjects());
        $this->runFor(120);
        $this->assertSame(['Daily summary, Wed, Oct 28: all clear'], $this->subjects());
    }

    public function test_a_missed_summary_goes_at_the_next_chance_that_day_once(): void
    {
        $this->at('2026-10-28 16:40');
        $this->dailyCheck(MoneyCheck::STATUS_PASSED);
        $this->runFor(60);
        $this->assertSame(['Daily summary, Wed, Oct 28: all clear'], $this->subjects());
    }

    public function test_after_a_whole_missed_day_it_covers_that_day_too(): void
    {
        $this->errors(1);
        $this->check();
        $this->at('2026-10-29 08:00');
        $this->dailyCheck(MoneyCheck::STATUS_PASSED);
        $this->check();
        $mail = $this->mails()->sole();
        $this->assertStringContainsString('Local Goods since Tue, Oct 27, 3:00 PM Eastern.', $this->text($mail));
        $this->assertStringContainsString('App errors: 1, of 1 kind.', $this->text($mail));
    }

    /** @return array<string, array{string, string, string}> just before 8:00 in DC, 8:00 in DC and the date, on each clock change */
    public static function clockChanges(): array
    {
        return [
            'clocks go back (EST begins)' => ['2026-11-01 12:55', '2026-11-01 13:00', 'Sun, Nov 1'],
            'the day before' => ['2026-10-31 11:55', '2026-10-31 12:00', 'Sat, Oct 31'],
            'clocks go forward (EDT begins)' => ['2027-03-14 11:55', '2027-03-14 12:00', 'Sun, Mar 14'],
            'the day before that' => ['2027-03-13 12:55', '2027-03-13 13:00', 'Sat, Mar 13'],
        ];
    }

    #[DataProvider('clockChanges')]
    public function test_eight_in_dc_whatever_the_clock_change(string $before, string $atEight, string $date): void
    {
        $this->travelTo(CarbonImmutable::parse($before, 'UTC'));
        $this->dailyCheck(MoneyCheck::STATUS_PASSED);
        $this->check();
        $this->assertSame([], $this->subjects());
        $this->travelTo(CarbonImmutable::parse($atEight, 'UTC'));
        $this->check();
        $this->runFor(180);
        $this->assertSame(["Daily summary, {$date}: all clear"], $this->subjects());
    }

    public function test_every_five_minutes_through_both_clock_changes_is_one_summary_a_day(): void
    {
        foreach (['2026-10-31', '2027-03-13'] as $day) {
            $from = count($this->subjects());
            $this->at($day.' 00:00');
            for ($i = 0; $i < 3 * 24 * 2; $i++) {
                app(AlertSender::class)->sendDue();
                $this->travel(30)->minutes();
            }
            $this->assertCount(3, array_unique(array_slice($this->subjects(), $from)));
            $this->assertCount(3, array_slice($this->subjects(), $from));
        }
    }

    public function test_the_subject_says_what_most_needs_a_person(): void
    {
        $this->assertSame('1 urgent problem open', DailySummary::subject(1, 3, 1, 2));
        $this->assertSame('2 urgent problems open', DailySummary::subject(2, 0, 0, 0));
        $this->assertSame('3 payments waiting', DailySummary::subject(0, 3, 0, 2));
        $this->assertSame('1 payment and 2 refund requests waiting', DailySummary::subject(0, 1, 2, 0));
        $this->assertSame('1 smaller problem', DailySummary::subject(0, 0, 0, 1));
        $this->assertSame('all clear', DailySummary::subject(0, 0, 0, 0));
    }

    public function test_payments_waiting_are_counted_in_the_subject_with_the_late_ones(): void
    {
        $ids = Redemption::orderBy('id')->limit(3)->pluck('id');
        DB::table('redemptions')->whereIn('id', $ids)->update(['status' => Redemption::STATUS_UNDER_REVIEW, 'created_at' => now()]);
        DB::table('redemptions')->where('id', $ids[0])->update(['created_at' => now()->subDays(10)]);
        $text = $this->summary('3 payments waiting');
        $this->assertStringContainsString('Payments: 3 waiting, 1 of them for more than 3 days.', $text);
        $this->assertStringContainsString('Refund requests: none waiting.', $text);
    }

    public function test_a_failed_daily_check_is_still_open_with_what_to_do_and_not_under_working(): void
    {
        $this->at('2026-10-28 08:00');
        $this->dailyCheck(MoneyCheck::STATUS_FAILED);
        $this->check();
        $text = $this->text($this->mails()->last());
        $this->assertStringContainsString('Still open', $text);
        $this->assertStringContainsString('The Daily Check found a problem. Open since Wed, Oct 28, 8:00 AM Eastern.', $text);
        $this->assertStringContainsString('What to do: '.AlertKind::DailyCheckFailed->whatToDo(), $text);
        $this->assertStringNotContainsString('Daily Check:', $text);
        $this->assertStringContainsString('Scheduler: running.', $text);
        $this->assertSame('Daily summary, Wed, Oct 28: 1 urgent problem open', last($this->subjects()));
    }

    #[DataProvider('notFine')]
    public function test_working_lists_the_daily_check_only_when_it_is_fine(string $status, bool $whole, string $line): void
    {
        $text = $this->summary('1 smaller problem', fn () => $this->dailyCheck($status, $whole));
        $this->assertStringContainsString($line, $text);
        $this->assertStringNotContainsString('Daily Check: finished', $text);
    }

    public static function notFine(): array
    {
        return ['could not finish' => [MoneyCheck::STATUS_ERROR, false, 'could not finish'], 'not everything read' => [MoneyCheck::STATUS_PASSED, false, 'could not check everything']];
    }

    public function test_every_open_item_in_a_summary_says_what_to_do(): void
    {
        foreach (AlertKind::cases() as $kind) {
            AlertProblem::create(['kind' => $kind, 'open_key' => 'x'.$kind->value, 'level' => 'urgent', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        }
        $text = $this->text(app(DailySummary::class)->write(CarbonImmutable::now('America/New_York')));
        $this->assertSame(count(AlertKind::cases()), substr_count($text, 'What to do: '));
        foreach (AlertKind::cases() as $kind) {
            $this->assertStringContainsString($kind->title().'. Open since', $text);
        }
    }

    public function test_smaller_problems_are_counted_and_are_never_all_clear(): void
    {
        $this->errors(2);
        AlertFile::scheduled('php artisan sandbox:prune');
        EmailSend::create(['type' => 'invite', 'recipient_hash' => 'example', 'status' => EmailSendStatus::Failed, 'created_at' => now()]);
        $text = $this->summary('3 smaller problems');
        $this->assertStringContainsString('App errors: 2, of 1 kind. TypeError at app/Support/Example.php:42, page employer.dashboard.', $text);
        $this->assertStringContainsString('Scheduled commands that failed: 1. sandbox:prune.', $text);
        $this->assertStringContainsString('Emails that failed: 1.', $text);
    }

    public function test_something_that_cannot_be_read_is_never_all_clear_or_fixed(): void
    {
        $this->server['disk'] = 90;
        $this->check();
        $this->mock(ServerHealth::class)->shouldReceive('diskPercent')->andThrow(new RuntimeException('example'))->shouldReceive('memoryPercent')->andReturn(10);
        app()->forgetScopedInstances();   // a new run
        $this->runFor(60);
        $this->assertSame(1, AlertProblem::open()->where('kind', AlertKind::DiskFull)->whereNull('clear_since')->count(), 'Not looked at is not fixed');

        AlertProblem::query()->delete();
        $this->assertStringContainsString('Could not be checked this time: the server\'s disk is nearly full', $this->summary());
        $this->assertStringNotContainsString('all clear', last($this->subjects()));
    }

    /** Tomorrow's 8:00 summary, as text. */
    private function summary(?string $subject = null, ?callable $before = null): string
    {
        $this->travel(5)->minutes();
        app(ErrorCounts::class)->save();
        $this->travelTo(CarbonImmutable::parse('2026-10-28 08:00', 'America/New_York')->utc());
        $before === null ? $this->dailyCheck(MoneyCheck::STATUS_PASSED) : $before();
        $this->check();
        if ($subject !== null) {
            $this->assertSame('Daily summary, Wed, Oct 28: '.$subject, last($this->subjects()));
        }

        return $this->text($this->mails()->last());
    }

    // --- Sending ---

    public function test_a_failed_send_is_tried_again_and_breaks_nothing(): void
    {
        $answers = [EmailSendStatus::Failed, new RuntimeException('example'), EmailSendStatus::Sent];
        $outbox = $this->mock(Outbox::class);
        $outbox->shouldReceive('send')->times(3)->andReturnUsing(function () use (&$answers) {
            $answer = array_shift($answers);

            return $answer instanceof RuntimeException ? throw $answer : $answer;
        });
        $this->server['disk'] = 90;
        $this->runFor(30);
        $this->assertSame(['service_failed', 'failed', 'sent'], AlertSend::where('kind', 'urgent')->orderBy('id')->pluck('status')->all());
    }

    public function test_when_email_is_down_for_hours_it_tries_every_half_hour(): void
    {
        $outbox = $this->mock(Outbox::class);
        $outbox->shouldReceive('send')->andReturn(EmailSendStatus::Failed);
        $this->server['disk'] = 90;
        $this->runFor(240);
        $this->assertLessThan(14, AlertSend::where('status', 'service_failed')->count());
        $this->assertNull(AlertProblem::sole()->start_email_id, 'Still waiting to be sent');
    }

    /** A second run while the first is still sending finds nothing left to send. */
    public function test_two_runs_at_once_send_each_email_once(): void
    {
        $sent = [];
        $this->mock(Outbox::class)->shouldReceive('send')->andReturnUsing(function (AlertEmail $m) use (&$sent) {
            $sent[] = $m->envelope()->subject;
            if (count($sent) < 10) {
                app()->make(AlertSender::class)->sendDue();
            }

            return EmailSendStatus::Sent;
        });
        $this->at('2026-10-28 08:00');
        $this->dailyCheck(MoneyCheck::STATUS_PASSED);
        $this->server['disk'] = 90;
        app(AlertProblems::class)->update();
        app(AlertSender::class)->sendDue();
        $this->assertEqualsCanonicalizing(['Urgent: the server\'s disk is nearly full', 'Daily summary, Wed, Oct 28: 1 urgent problem open'], $sent);
    }

    public function test_an_urgent_send_that_stopped_half_way_goes_again_and_a_summary_does_not(): void
    {
        $this->at('2026-10-28 08:00');
        $this->dailyCheck(MoneyCheck::STATUS_PASSED);
        $stopped = fn (string $key, string $kind) => AlertSend::create(['key' => $key, 'kind' => $kind, 'status' => 'sending', 'attempted_at' => now()])->id;
        $stopped('summary:2026-10-28', 'summary');
        $this->server['disk'] = 90;
        app(AlertProblems::class)->update();
        AlertProblem::query()->update(['start_email_id' => $stopped('urgent:example', 'urgent')]);

        $this->check();
        $this->assertSame([], $this->subjects());
        $this->runFor(20);
        $this->assertSame(['Urgent: the server\'s disk is nearly full'], $this->subjects());
    }

    public function test_off_sends_nothing_but_still_lists_and_sends_once_switched_on(): void
    {
        config(['alerts.email' => null]);
        $this->server['disk'] = 90;
        $this->runFor(10);
        config(['alerts.email' => self::TO, 'mail.default' => 'log']);
        $this->runFor(10);
        $this->assertSame([], $this->subjects());
        $this->assertSame(0, EmailSend::count());
        $this->assertSame(1, AlertProblem::open()->count());

        config(['mail.default' => 'ses']);
        $this->check(5);
        $this->assertCount(1, $this->subjects());
    }

    public function test_nothing_personal_reaches_the_file_the_database_or_an_email(): void
    {
        $secrets = ['Jamie Example', 'jamie@inbox.test', 'sk_test_not_a_real_key', '4242 4242 4242 4242', 'tr_example_123', 'secret-token-example'];
        Route::get('/example-crash/{who}', fn () => throw new RuntimeException(implode(' | ', $secrets)))->name('example.crash');
        for ($i = 0; $i < 6; $i++) {
            $this->get('/example-crash/secret-token-example?email=jamie@inbox.test')->assertStatus(500);
        }
        $file = file_get_contents($this->alertFile);
        $this->check();
        $this->summary();
        $this->assertGreaterThanOrEqual(2, $this->mails()->count());

        $everything = $file.json_encode([AppError::all(), AlertProblem::all(), AlertSend::all(), DB::table('alert_state')->get(), EmailSend::all()])
            .$this->mails()->map(fn ($m) => $m->envelope()->subject.$m->render())->implode('');
        $this->assertStringContainsString('example.crash', $everything);
        foreach ([...$secrets, self::TO] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
    }

    public function test_without_its_tables_payments_pages_and_errors_still_work(): void
    {
        foreach (['alert_state', 'app_errors', 'alert_problems', 'alert_emails'] as $table) {
            Schema::disableForeignKeyConstraints();
            Schema::drop($table);
        }
        $purchase = $this->buy(5000);
        $this->assertSame('paid', $purchase->refresh()->status);
        $this->get('/')->assertOk();
        $this->artisan('alerts:check')->assertFailed();
    }

    public function test_it_is_scheduled_every_five_minutes_after_the_daily_check(): void
    {
        $commands = collect(app(Schedule::class)->events());
        $alerts = $commands->filter(fn ($e) => str_contains((string) $e->command, 'alerts:check'));
        $this->assertCount(1, $alerts);
        $this->assertSame('*/5 * * * *', $alerts->first()->expression);
        $this->assertTrue($alerts->first()->withoutOverlapping);
        $this->assertGreaterThan($commands->search(fn ($e) => str_contains((string) $e->command, 'money:daily-check')), $alerts->keys()->first());
    }

    public function test_memory_counts_what_linux_can_free(): void
    {
        $this->assertSame(75, ServerHealth::memoryIn("MemTotal:        1000 kB\nMemFree:           50 kB\nMemAvailable:     250 kB\n"));
        $this->assertNull(ServerHealth::memoryIn(''));
    }

    private function backOnTheStrongLogin(): void
    {
        AlertState::set(AlertState::LIMITED_LOGIN_SINCE, now()->subDay()->toImmutable());
        $this->mock(DatabaseRights::class)->allows('tableChanges')->andReturn(['CREATE', 'ALTER', 'DROP']);
    }
}
