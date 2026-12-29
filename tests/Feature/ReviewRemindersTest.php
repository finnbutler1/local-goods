<?php

namespace Tests\Feature;

use App\Enums\DenialReason;
use App\Enums\EmailCategory;
use App\Enums\Role;
use App\Mail\PaymentDecidedEmail;
use App\Mail\ReviewReminderEmail;
use App\Models\CreditLedgerEntry;
use App\Models\District;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Models\RedemptionDecision;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\Email\EmailOptOuts;
use App\Services\PayCodes;
use App\Services\RedemptionReviewService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SendsEmail;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/** ADR 0059, steps 6 and 7: reminders to the people who decide, and the email once a payment is decided. */
class ReviewRemindersTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate, SendsEmail;

    private Merchant $shop;

    private User $bidAdmin;

    private User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(88, 'hold'));
        $this->emailOn();
        $this->shop = Merchant::where('user_id', $this->signIn(Role::Merchant)->id)->firstOrFail();
        DB::table('users')->where('id', $this->signIn(Role::PlatformAdmin)->id)->update(['email' => 'local.goods@inbox.test']);
        $this->platformAdmin = $this->signIn(Role::PlatformAdmin);
        $this->bidAdmin = User::factory()->role(Role::BidAdmin)->create(['email' => 'reviewer@inbox.test']);
    }

    /** Friday 2026-10-23, DC time. */
    private function at(string $time, string $day = '2026-10-23'): void
    {
        $this->travelTo(Carbon::parse("{$day} {$time}", 'America/New_York')->utc());
    }

    private function waiting(int $cents = 100): Redemption
    {
        $employee = Employee::where('user_id', $this->signIn(Role::Employee)->id)->firstOrFail();

        return app(PayCodes::class)->confirm(app(PayCodes::class)->issue($employee, $this->shop, $cents), $this->shop);
    }

    /** Runs it every five minutes, as the scheduler does. @return list<string> when each email went, DC time */
    private function runUntil(string $day, string $time, ?string $to = null): array
    {
        $end = Carbon::parse("{$day} {$time}", 'America/New_York');
        $before = Mail::sent(ReviewReminderEmail::class)->count();
        $when = [];
        while (now()->lt($end)) {
            $this->artisan('payments:remind-reviewers')->assertSuccessful();
            $all = Mail::sent(ReviewReminderEmail::class);
            foreach ($all->slice($before) as $mail) {
                if ($to === null || $mail->hasTo($to)) {
                    $when[] = now()->setTimezone('America/New_York')->format('D H:i');
                }
            }
            $before = $all->count();
            $this->travel(5)->minutes();
        }

        return $when;
    }

    public function test_after_thirty_minutes_then_four_hours_then_once_a_day(): void
    {
        $this->at('09:00');
        $this->waiting();
        $this->travel(1)->minutes();
        $this->waiting();

        $this->assertSame(['Fri 09:31', 'Fri 13:31', 'Sat 12:31', 'Sun 11:31'], $this->runUntil('2026-10-25', '20:00', 'reviewer@inbox.test'));
        $mail = Mail::sent(ReviewReminderEmail::class)->first();
        $this->assertSame(2, $mail->count, 'one email covers everything waiting');
        $this->assertSame('31 minutes', $mail->longest);
    }

    public function test_a_quiet_night_sends_one_email_in_the_morning_not_a_burst(): void
    {
        $this->at('19:45');
        $this->waiting();

        // Overnight three were "due": 20:15, 00:15 and the next day's. One goes at 8, the next four hours after that one.
        $this->assertSame(['Sat 08:00', 'Sat 12:00'], $this->runUntil('2026-10-24', '20:00', 'reviewer@inbox.test'));
    }

    public function test_a_weekend_with_the_scheduler_stopped_sends_one_email_when_it_is_back(): void
    {
        $this->at('10:00');
        foreach (range(1, 5) as $i) {
            $this->waiting();
        }
        $this->at('07:00', '2026-10-26');   // Monday; nothing ran since Friday morning

        $this->assertSame(['Mon 08:00', 'Mon 12:00'], $this->runUntil('2026-10-26', '20:00', 'reviewer@inbox.test'));
        $this->assertCount(2, Mail::sent(ReviewReminderEmail::class)->filter(fn ($m) => $m->hasTo('local.goods@inbox.test')), 'Local Goods, after a day: no burst either');
        $this->assertSame(5, Mail::sent(ReviewReminderEmail::class)->first()->count);
    }

    public function test_a_busy_day_or_a_failing_email_service_never_sends_more_than_one_an_hour(): void
    {
        $this->at('09:00');
        $sent = [];
        foreach (range(1, 8) as $i) {
            $payment = $this->waiting();
            $until = now()->setTimezone('America/New_York')->addMinutes(35);
            $sent = [...$sent, ...$this->runUntil('2026-10-23', $until->format('H:i'), 'reviewer@inbox.test')];
            app(RedemptionReviewService::class)->approve($payment, $this->bidAdmin, 'Checked with the shop.');
        }
        $this->assertGreaterThan(1, count($sent));
        $this->assertLessThanOrEqual(5, count($sent), implode(', ', $sent));

        // Each try fails: it is tried again after an hour, not every five minutes.
        DB::table('email_sends')->delete();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('no answer'));
        $this->at('09:00', '2026-10-28');
        $this->waiting();
        $this->at('09:30', '2026-10-28');
        while (now()->lt(Carbon::parse('2026-10-28 11:29', 'America/New_York'))) {
            $this->artisan('payments:remind-reviewers')->assertSuccessful();
            $this->travel(5)->minutes();
        }
        $this->assertSame(2, DB::table('email_sends')->where('status', 'failed')->where('user_id', $this->bidAdmin->id)->count());
    }

    public function test_local_goods_hears_after_a_day_or_from_the_start_when_no_bid_admin_can_get_email(): void
    {
        $this->at('09:00');
        $this->waiting();
        $this->assertSame(['Sat 09:00', 'Sat 13:00'], $this->runUntil('2026-10-24', '20:00', 'local.goods@inbox.test'));

        DB::table('email_sends')->delete();
        DB::table('organization_memberships')->where('user_id', $this->bidAdmin->id)->update(['revoked_at' => now()]);
        $this->at('09:00', '2026-10-27');
        DB::table('redemptions')->where('status', 'under_review')->update(['created_at' => now()]);
        $this->assertSame(['Tue 09:30'], $this->runUntil('2026-10-27', '10:00', 'local.goods@inbox.test'));
    }

    public function test_only_the_districts_own_bid_admins_and_nothing_when_nothing_waits_or_email_is_off(): void
    {
        $this->at('09:00');
        $elsewhere = User::factory()->role(Role::BidAdmin)->create(['email' => 'elsewhere@inbox.test']);
        DB::table('organization_memberships')->where('user_id', $elsewhere->id)->update(['organization_id' => District::where('id', '!=', $this->shop->district_id)->value('id') ?? 9999]);
        $this->runUntil('2026-10-23', '10:00');
        Mail::assertNothingSent();

        $this->waiting();
        $this->runUntil('2026-10-23', '11:00');
        Mail::assertSent(ReviewReminderEmail::class, 1);
        Mail::assertSent(ReviewReminderEmail::class, fn ($m) => $m->hasTo('reviewer@inbox.test'));

        $this->emailOff();
        $this->travel(5)->hours();
        $this->artisan('payments:remind-reviewers')->expectsOutputToContain('Email is off')->assertSuccessful();
        Mail::assertNothingSent();
    }

    public function test_a_reminder_names_no_one_and_never_decides_or_changes_a_payment(): void
    {
        $this->at('09:00');
        $payment = $this->waiting(850);
        $before = [$payment->fresh()->getAttributes(), CreditLedgerEntry::count(), RedemptionDecision::count()];
        $this->runUntil('2026-10-30', '12:00');

        $this->assertSame($before, [$payment->fresh()->getAttributes(), CreditLedgerEntry::count(), RedemptionDecision::count()]);
        foreach (Mail::sent(ReviewReminderEmail::class) as $mail) {
            $this->assertDoesNotMatchRegularExpression('/\$|8\.50|Farragut|Jordan|Rivera|J\.R\.|Meridian|risk|suspicio|fraud detection|limit/i', $mail->render());
        }
        foreach (['app/Services/Reviews/ReviewReminders.php', 'app/Console/Commands/RemindReviewers.php'] as $file) {
            $this->assertDoesNotMatchRegularExpression('/RedemptionReviewService|CreditLedger|->(approve|deny|cancel|update|save|delete|forceFill|increment)\(|::create\(|DB::/', File::get(base_path($file)), $file);
        }
    }

    public function test_the_decision_email_goes_once_to_each_and_says_only_where_to_look(): void
    {
        $this->at('09:00');
        $payment = $this->waiting(850);
        DB::table('users')->where('id', $payment->employee->user_id)->update(['email' => 'employee@inbox.test']);
        DB::table('users')->where('id', $this->shop->user_id)->update(['email' => 'shop@inbox.test']);
        config(['demo.accounts.employee.email' => 'other@inbox.test']);

        $this->actingAs($this->signIn(Role::BidAdmin));
        app(RedemptionReviewService::class)->deny($payment, $this->bidAdmin, 'DECIDERS-ONLY words.', DenialReason::SuspectedAbuse);

        Mail::assertSent(PaymentDecidedEmail::class, 2);
        $text = [];
        foreach (Mail::sent(PaymentDecidedEmail::class) as $mail) {
            $html = $mail->render();
            $this->assertDoesNotMatchRegularExpression('/\$|8\.50|Farragut|Jordan|J\.R\.|Meridian|approved|denied|refused|credits|DECIDERS|suspected|fraud/i', $html);
            $this->assertStringContainsString('/email/unsubscribe', $html);
            $text[$mail->to[0]['address']] = strip_tags($html);
        }
        $this->assertStringContainsString('A payment you made on Oct 23 has been decided. Open your wallet to see it:', $text['employee@inbox.test']);
        $this->assertStringContainsString('A payment to your shop on Oct 23 has been decided. Open your sales to see it:', $text['shop@inbox.test']);
    }

    public function test_no_decision_email_for_a_cancel_a_demo_login_or_someone_who_turned_it_off(): void
    {
        $this->at('09:00');
        // Both are shared demo logins here.
        app(RedemptionReviewService::class)->approve($this->waiting(), $this->bidAdmin, 'Checked with the shop.');
        Mail::assertNotSent(PaymentDecidedEmail::class);

        DB::table('users')->where('id', $this->shop->user_id)->update(['email' => 'shop@inbox.test']);
        app(RedemptionReviewService::class)->cancel($this->waiting(), $this->shop->user()->firstOrFail());
        Mail::assertNotSent(PaymentDecidedEmail::class);
        EmailOptOuts::stop('shop@inbox.test', EmailCategory::PaymentUpdates);
        app(RedemptionReviewService::class)->approve($this->waiting(), $this->bidAdmin, 'Checked with the shop.');
        Mail::assertNotSent(PaymentDecidedEmail::class);
    }
}
