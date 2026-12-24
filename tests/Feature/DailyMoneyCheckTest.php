<?php

namespace Tests\Feature;

use App\Console\Commands\DailyMoneyCheck;
use App\Enums\Role;
use App\Models\MoneyCheck;
use App\Models\SolvencyCheckRun;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * The daily money check (ADR 0051): it finds what is wrong, never changes the
 * ledger or Stripe, runs from the existing scheduler, and Admin Home says so
 * when it hasn't finished for 24 hours, but not right after the first deploy.
 */
class DailyMoneyCheckTest extends TestCase
{
    use MakesCorrections;
    use MakesDashboardRefunds;
    use MakesStripeChanges;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use UsesFakeStripe;

    private const OVERDUE = 'No daily money check has finished in the last 24 hours';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->withoutSeededCorrections();
        $this->fakeStripe();
        $this->newEmployer();
    }

    public function test_all_good_is_a_pass_and_nothing_in_the_ledger_or_stripe_changes(): void
    {
        $this->buy(5000);
        $before = collect($this->moneyRows())->except('money_checks')->all();
        $stripe = [$this->stripe->transfers, $this->stripe->refunds, $this->stripe->paymentIntents];

        $this->artisan('money:daily-check')->expectsOutputToContain('No problem found.')->assertSuccessful();

        $check = MoneyCheck::sole();
        $this->assertSame([MoneyCheck::STATUS_PASSED, true, 0, 0], [$check->status, $check->fully_checked, $check->mismatch_count, $check->open_shortfall_cents]);
        $this->assertSame(['daily', true], [$check->solvencyCheck->trigger, $check->solvencyCheck->passed]);
        $this->assertSame($before, collect($this->moneyRows())->except('money_checks')->all());
        $this->assertSame($stripe, [$this->stripe->transfers, $this->stripe->refunds, $this->stripe->paymentIntents]);
        $this->home()->assertSee('Daily Check')->assertSee('The ledger and Stripe agreed')->assertDontSee(self::OVERDUE);
    }

    #[DataProvider('problems')]
    public function test_a_problem_is_found_and_only_reported(string $what): void
    {
        $purchase = $this->buy(10000);
        $id = match ($what) {
            'refund' => $this->dashboardRefund($purchase, 4000),
            'dispute' => $this->dispute($purchase, 4000),
            'bank payout' => ($this->stripe->payouts[] = ['id' => 'po_test_fake', 'object' => 'payout', 'amount' => 2500, 'currency' => 'usd', 'status' => 'paid', 'created' => time()])['id'],
        };
        $before = collect($this->moneyRows())->except('money_checks')->all();
        $this->artisan('money:daily-check')->expectsOutputToContain('Found a problem.')->assertSuccessful();

        $check = MoneyCheck::sole();
        $this->assertSame([MoneyCheck::STATUS_FAILED, true, 1], [$check->status, $check->fully_checked, $check->mismatch_count]);
        $this->assertStringContainsString($id, $check->mismatches[0]);
        $this->assertSame($before, collect($this->moneyRows())->except('money_checks')->all(), 'It never repairs anything');
        $this->home()->assertSee('Problem')->assertSee('1 difference with Stripe.');
    }

    public static function problems(): array
    {
        return ['a refund the ledger lacks' => ['refund'], 'a dispute' => ['dispute'], 'a payout to a bank' => ['bank payout']];
    }

    public function test_an_open_shortfall_is_a_problem_even_when_stripe_and_the_ledger_agree(): void
    {
        $purchase = $this->buy(10000);
        $this->give(7000);
        $this->tell($this->dashboardRefund($purchase, 10000));
        $this->artisan('money:daily-check')->assertSuccessful();
        $check = MoneyCheck::sole();
        $this->assertSame([MoneyCheck::STATUS_FAILED, 0, 7000], [$check->status, $check->mismatch_count, $check->open_shortfall_cents]);
        $this->home()->assertSee('The solvency check failed.')->assertSee('$70.00 is still missing after refunds or disputes.');
    }

    public function test_not_everything_read_is_never_a_pass_on_admin_home(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $this->dashboardRefund('pi_test_other_'.$i, 100);
        }
        $this->artisan('money:daily-check')->expectsOutputToContain('not everything could be checked')->assertSuccessful();
        $this->assertFalse(MoneyCheck::sole()->fully_checked);
        $card = str($this->home()->getContent())->after('data-home-card="money-check"')->before('</section>')->toString();
        $this->assertStringContainsString('Not fully checked', $card);
        $this->assertStringNotContainsString('Pass', $card);
        $this->assertStringNotContainsString('text-ok', $card);
    }

    public function test_stripe_down_is_not_finished_and_the_hourly_line_tries_again(): void
    {
        $this->travelTo(Carbon::parse('2026-10-26 10:00', 'UTC'));
        $this->stripe->balanceFailures = 1;
        $this->artisan('money:daily-check')->expectsOutputToContain('tried again within the hour')->assertSuccessful();
        $this->assertSame([MoneyCheck::STATUS_ERROR, 1], [MoneyCheck::sole()->status, MoneyCheck::sole()->attempts]);

        $this->travelTo(Carbon::parse('2026-10-26 10:20', 'UTC'));
        $this->artisan('money:daily-check --if-needed')->assertSuccessful();
        $this->assertSame([MoneyCheck::STATUS_PASSED, 2], [MoneyCheck::sole()->status, MoneyCheck::sole()->attempts]);
        $runs = SolvencyCheckRun::count();
        $this->travelTo(Carbon::parse('2026-10-26 11:20', 'UTC'));
        $this->artisan('money:daily-check --if-needed')->expectsOutputToContain('has finished')->assertSuccessful();
        $this->assertSame([1, $runs], [MoneyCheck::count(), SolvencyCheckRun::count()], 'Nothing to do again today');

        $this->travelTo(Carbon::parse('2026-10-27 09:20', 'UTC'));
        $this->artisan('money:daily-check --if-needed')->expectsOutputToContain('not due yet')->assertSuccessful();
        $this->assertSame(1, MoneyCheck::count());
    }

    public function test_it_is_on_the_scheduler_once_a_day_with_a_retry_every_hour(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'money:daily-check'));
        $this->assertEqualsCanonicalizing(['0 '.DailyMoneyCheck::HOUR_UTC.' * * *', '20 * * * *'], $events->pluck('expression')->all());
        foreach ($events as $event) {
            $this->assertSame(['UTC', true, storage_path('logs/money-check.log')], [$event->timezone, $event->withoutOverlapping, $event->output]);
            foreach ([true, false] as $on) {
                config(['demo_activity.enabled' => $on]);
                $this->assertTrue($event->filtersPass($this->app));
            }
        }
    }

    public function test_no_warning_right_after_the_first_deploy_but_after_24_hours(): void
    {
        $this->travelTo(Carbon::parse('2026-12-28 20:00', 'UTC'));
        $this->artisan('money:daily-check --expect')->expectsOutputToContain('expected within 24 hours')->assertSuccessful();
        $this->artisan('money:daily-check --expect')->expectsOutputToContain('already expected');
        $this->assertSame(1, MoneyCheck::count());
        $this->home()->assertDontSee(self::OVERDUE)->assertSee('Not run yet');

        $this->travel(24)->hours();
        $this->home()->assertDontSee(self::OVERDUE);
        $this->travel(1)->minutes();
        $this->home()->assertSee(self::OVERDUE)->assertSee('None has finished yet.');

        $this->artisan('money:daily-check')->assertSuccessful();
        $this->home()->assertDontSee(self::OVERDUE);
    }

    public function test_a_first_check_that_fails_hours_after_the_deploy_does_not_warn_early(): void
    {
        $this->travelTo(Carbon::parse('2026-12-28 08:00', 'UTC'));
        $this->artisan('money:daily-check --expect');
        $this->travelTo(Carbon::parse('2026-12-28 10:00', 'UTC'));
        $this->stripe->balanceFailures = 1;
        $this->artisan('money:daily-check');
        $this->assertSame([MoneyCheck::STATUS_ERROR, 1], [MoneyCheck::sole()->status, MoneyCheck::sole()->attempts]);
        $this->home()->assertDontSee(self::OVERDUE);
        $this->travelTo(Carbon::parse('2026-12-29 08:01', 'UTC'));
        $this->home()->assertSee(self::OVERDUE)->assertSee('The last try stopped');
    }

    public function test_a_check_that_stops_for_a_day_is_warned_about_on_live_even_with_no_rows(): void
    {
        $this->home()->assertDontSee(self::OVERDUE);
        $this->assertSame(0, MoneyCheck::count());
        config(['services.cloudfront.enforce' => false]);
        $this->app->detectEnvironment(fn () => 'production');
        $this->home()->assertSee(self::OVERDUE);
        $this->app->detectEnvironment(fn () => 'testing');

        $this->artisan('money:daily-check');
        $this->travel(25)->hours();
        $this->home()->assertSee(self::OVERDUE)->assertSee('The last one finished');
    }

    public function test_only_the_platform_admin_sees_the_card_and_the_warning(): void
    {
        $this->artisan('money:daily-check');
        $this->travel(25)->hours();
        $this->signIn(Role::BidAdmin);
        $this->get(route('bid-admin.home'))->assertOk()->assertDontSee(self::OVERDUE)->assertDontSee('Daily Check');
    }

    public function test_the_deploy_notes_it_after_the_migrations_and_can_never_be_stopped_by_it(): void
    {
        $hook = file_get_contents(base_path('.platform/hooks/predeploy/01_database.sh'));
        $line = 'php artisan money:daily-check --expect --no-interaction || true';
        $this->assertStringContainsString($line."\n", $hook);
        $this->assertGreaterThan(strpos($hook, 'php artisan migrate --force'), strpos($hook, $line));
    }

    private function home()
    {
        return $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertOk();
    }
}
