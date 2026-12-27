<?php

namespace Tests\Feature;

use App\Enums\AlertKind;
use App\Enums\EmailSendStatus;
use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Mail\AlertEmail;
use App\Mail\LocalGoodsMail;
use App\Mail\PasswordResetEmail;
use App\Mail\TestEmail;
use App\Models\AlertProblem;
use App\Models\AlertSend;
use App\Models\User;
use App\Services\Alerts\AlertSender;
use App\Services\Alerts\AlertWriter;
use App\Services\Email\Outbox;
use App\Services\ReviewerLinks;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\SendsEmail;
use Tests\TestCase;

/**
 * Alerts reach exactly the address in ALERT_EMAIL, even when it is also a
 * reviewer's, a shared demo or a removed login (ADR 0055). No other email
 * does, no other address does, and the login itself gains nothing.
 */
class AlertAddressTest extends TestCase
{
    use DuringJudging, RefreshDatabase, SendsEmail;

    private const OWNER = 'site.owner@inbox.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->emailOn();
        config(['alerts.email' => self::OWNER]);
    }

    /** @return array<string, array{string}> */
    public static function logins(): array
    {
        return ['a reviewer' => ['reviewer'], 'a removed reviewer' => ['removed reviewer'], 'a shared demo login' => ['shared demo'], 'a removed login' => ['removed']];
    }

    private function login(string $which, string $email = self::OWNER): User
    {
        if ($which === 'shared demo') {
            config(['demo.accounts.employee.email' => $email]);
        }
        $user = str_contains($which, 'reviewer')
            ? User::factory()->role(Role::Judge)->create(['reviewer_type' => ReviewerType::ContestJudge, 'email' => $email])
            : User::factory()->role(Role::EmployerAdmin)->create(['email' => $email]);
        if (str_contains($which, 'removed')) {
            $user->forceFill(['revoked_at' => now()])->save();
        }

        return $user->refresh();
    }

    private function send(LocalGoodsMail $mail, string $to, ?User $user = null): EmailSendStatus
    {
        return app(Outbox::class)->send($mail, $to, $user);
    }

    #[DataProvider('logins')]
    public function test_an_alert_reaches_the_owners_address_whoever_else_uses_it(string $which): void
    {
        $user = $this->login($which);
        $this->assertSame(EmailSendStatus::Sent, $this->send(AlertWriter::sample(), self::OWNER));
        $this->assertSame(EmailSendStatus::Sent, $this->send(AlertWriter::sample(), self::OWNER, $user));
        Mail::assertSent(AlertEmail::class, 2);
    }

    #[DataProvider('logins')]
    public function test_every_other_email_to_that_address_is_still_refused(string $which): void
    {
        $user = $this->login($which);
        // One of every kind of email but alerts, built without its own details: Outbox decides before it reads them.
        $others = collect(glob(app_path('Mail/*.php')))->map(fn (string $f) => 'App\\Mail\\'.basename($f, '.php'))
            ->reject(fn (string $c) => in_array($c, [LocalGoodsMail::class, AlertEmail::class], true));
        $this->assertGreaterThanOrEqual(8, $others->count());
        $this->assertContains(PasswordResetEmail::class, $others);
        foreach ($others as $class) {
            $mail = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $this->assertSame(EmailSendStatus::Refused, $this->send($mail, self::OWNER), $class);
            $this->assertSame(EmailSendStatus::Refused, $this->send($mail, self::OWNER, $user), $class);
        }
        Mail::assertNothingSent();
    }

    #[DataProvider('logins')]
    public function test_an_alert_to_any_other_such_login_is_still_refused(string $which): void
    {
        $this->login($which, 'another.login@inbox.test');
        $this->assertSame(EmailSendStatus::Refused, $this->send(AlertWriter::sample(), 'another.login@inbox.test'));
        // Not the exact address, though the same login.
        $this->login('reviewer', 'Site.Owner@inbox.test');
        $this->assertSame(EmailSendStatus::Refused, $this->send(AlertWriter::sample(), 'Site.Owner@inbox.test'));
        // With nothing set, there is no exception at all.
        config(['alerts.email' => null]);
        $this->assertSame(EmailSendStatus::Refused, $this->send(AlertWriter::sample(), 'another.login@inbox.test'));
        Mail::assertNothingSent();
    }

    public function test_blocked_domains_and_a_wrong_format_are_still_refused(): void
    {
        foreach (['someone@meridianpolicygroup.com', 'someone@sandbox.invalid', 'someone@retired.invalid', 'someone@example.com'] as $address) {
            config(['alerts.email' => $address]);
            $this->assertSame(EmailSendStatus::Refused, $this->send(AlertWriter::sample(), $address), $address);
            $this->assertSame('refused', app(AlertSender::class)->sendSample()->status);
        }
        foreach (['not-an-address', 'one@inbox.test,two@inbox.test', 'Owner <owner@inbox.test>', ' '] as $address) {
            config(['alerts.email' => $address]);
            $this->assertFalse(AlertSender::on(), $address);
        }
        Mail::assertNothingSent();
    }

    /** Urgent, fixed, the daily summary and the sample, all the way through the real sender. */
    public function test_all_four_kinds_reach_a_reviewers_address(): void
    {
        $this->login('reviewer');
        $this->travelTo(CarbonImmutable::parse('2026-10-28 09:00', 'America/New_York')->utc());
        $old = AlertSend::create(['key' => 'old', 'kind' => 'urgent', 'status' => 'sent', 'attempted_at' => now()->subHours(2), 'sent_at' => now()->subHours(2)]);
        $row = ['level' => 'urgent', 'first_seen_at' => now()->subHours(2), 'last_seen_at' => now()];
        AlertProblem::create(['kind' => AlertKind::DiskFull, 'open_key' => 'disk_full'] + $row);
        AlertProblem::create(['kind' => AlertKind::MemoryFull, 'clear_since' => now()->subHour(), 'fixed_at' => now(), 'start_email_id' => $old->id] + $row);

        app(AlertSender::class)->sendDue();
        app(AlertSender::class)->sendSample();

        $this->assertSame(['urgent' => 'sent', 'fixed' => 'sent', 'summary' => 'sent', 'sample' => 'sent'],
            AlertSend::whereKeyNot($old->id)->orderBy('id')->pluck('status', 'kind')->all());
        Mail::assertSent(AlertEmail::class, 4);
    }

    /** Refused is tried again like any other failure, so a corrected setting is enough. */
    public function test_a_refused_alert_goes_once_the_address_is_right(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-28 09:00', 'America/New_York')->utc());
        config(['alerts.email' => 'someone@sandbox.invalid']);
        AlertProblem::create(['kind' => AlertKind::DiskFull, 'open_key' => 'disk_full', 'level' => 'urgent', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        app(AlertSender::class)->sendDue();
        $this->assertSame(['refused', 'refused'], AlertSend::orderBy('id')->pluck('status')->all());

        config(['alerts.email' => self::OWNER]);
        app(AlertSender::class)->sendDue();
        Mail::assertSent(AlertEmail::class, 2);
    }

    public function test_the_reviewer_login_gains_no_new_access(): void
    {
        $reviewer = $this->login('removed reviewer');
        $before = $reviewer->getAttributes();
        $this->assertSame('sent', app(AlertSender::class)->sendSample()->status);

        $this->assertSame($before, $reviewer->fresh()->getAttributes(), 'The login is unchanged');
        $this->assertSame(0, $reviewer->memberships()->count());
        $this->assertTrue($reviewer->fresh()->isReadOnly());
        $this->assertNull(app(ReviewerLinks::class)->userFor($reviewer->id.'.'.str_repeat('a', 48)));

        // No way in by password, and no reset email.
        $this->post(route('password.email'), ['email' => self::OWNER]);
        $this->post('/login', ['email' => self::OWNER, 'password' => 'password']);
        $this->assertGuest();
        $this->assertSame(EmailSendStatus::Refused, $this->send(new TestEmail('now'), self::OWNER));
        Mail::assertSentCount(1);

        // One that isn't removed still can't open or do anything an admin can.
        $reviewer->forceFill(['revoked_at' => null])->save();
        $this->actingAs($reviewer->fresh());
        $this->get(route('admin.alerts'))->assertForbidden();
        $this->post(route('admin.alerts.sample'))->assertForbidden();
        $this->get(route('admin.dashboard'))->assertForbidden();
        $this->assertFalse($reviewer->fresh()->can('send-sample-alert'));
        Mail::assertSentCount(1);
    }
}
