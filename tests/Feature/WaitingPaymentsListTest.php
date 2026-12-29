<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Controllers\BidAdmin\BidAdminController;
use App\Mail\ReviewReminderEmail;
use App\Models\Merchant;
use App\Models\MerchantStatusChange;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Alerts\DailySummary;
use App\Services\Reviews\ReviewReminders;
use App\Support\WaitingForAPerson;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SendsEmail;
use Tests\Concerns\TwoTenants;
use Tests\TestCase;

/**
 * An undecided payment is always on Fraud Review, however old and however
 * many newer payments there are, and the count, the list, the reminders and
 * the daily summary agree. The other queues never lose a waiting item either.
 */
class WaitingPaymentsListTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate, SendsEmail, TwoTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();
        $this->travelTo(Carbon::parse('2026-10-23 11:00', 'America/New_York')->utc());
        // Only the payments a test makes wait.
        DB::table('redemptions')->where('status', Redemption::STATUS_UNDER_REVIEW)->update(['status' => Redemption::STATUS_REJECTED]);
    }

    /** Copies of one row. @return list<int> their ids, in the order made */
    private function copies(string $table, int $id, int $count, callable $changes): array
    {
        $row = (array) DB::table($table)->find($id);
        unset($row['id'], $row['open_merchant_id']);   // the second is worked out by the database

        return array_map(fn (int $i) => (int) DB::table($table)->insertGetId([...$row, ...$changes($i)]), range(0, $count - 1));
    }

    /** Payments in one tenant's district: one every minute from $since. @return list<int> */
    private function payments(string $tenant, int $count, string $status, CarbonImmutable $since): array
    {
        return $this->copies('redemptions', $this->tenantIds($tenant)['clearedRedemption'], $count, fn (int $i) => ['status' => $status,
            'reviewed_by' => null, 'reviewed_at' => null, 'created_at' => $since->addMinutes($i), 'updated_at' => $since->addMinutes($i)]);
    }

    /** The payments in the waiting section of one page, in order. @return list<int> */
    private function listed(User $user, int $page = 1): array
    {
        $html = $this->actingAs($user)->get(route('bid-admin.dashboard', $page > 1 ? ['waiting' => $page] : []))->assertOk()->getContent();
        $section = substr($html, $from = strpos($html, 'data-waiting-payments'), strpos($html, 'id="recent-heading"') - $from);
        preg_match_all('/<li id="redemption-(\d+)"/', $section, $found);

        return array_map('intval', $found[1]);
    }

    private function shownCount(User $user): int
    {
        preg_match('/data-waiting-payments="(\d+)"/', $this->actingAs($user)->get(route('bid-admin.dashboard'))->getContent(), $found);

        return (int) $found[1];
    }

    public function test_old_waiting_payments_show_behind_hundreds_of_newer_ones_and_every_count_agrees(): void
    {
        $now = CarbonImmutable::now();
        $second = $this->payments('A', 1, Redemption::STATUS_UNDER_REVIEW, $now->subDays(20));
        $oldest = $this->payments('A', 1, Redemption::STATUS_UNDER_REVIEW, $now->subDays(35));
        $elsewhere = $this->payments('B', 1, Redemption::STATUS_UNDER_REVIEW, $now->subDays(30));
        $newer = $this->payments('A', 300, Redemption::STATUS_APPROVED, $now->subDays(2));
        $this->payments('B', 300, Redemption::STATUS_APPROVED, $now->subDays(2));
        $platform = $this->signIn(Role::PlatformAdmin);

        // The list: oldest first; a BID admin's own district only, the platform admin's every district.
        $this->assertSame([...$oldest, ...$second], $this->listed($this->tenantUser('A', Role::BidAdmin)));
        $this->assertSame($elsewhere, $this->listed($this->tenantUser('B', Role::BidAdmin)));
        $this->assertSame([...$oldest, ...$elsewhere, ...$second], $this->listed($platform));

        // The recent list is still there, with no waiting payment in it.
        $html = $this->actingAs($this->tenantUser('A', Role::BidAdmin))->get(route('bid-admin.dashboard'))->getContent();
        $recent = substr($html, strpos($html, 'id="recent-heading"'));
        $this->assertSame(BidAdminController::RECENT, substr_count($recent, '<li id="redemption-'));
        $this->assertStringContainsString('id="redemption-'.end($newer).'"', $recent);

        // Admin Home counts the same ones.
        foreach ([[$this->tenantUser('A', Role::BidAdmin), 2], [$this->tenantUser('B', Role::BidAdmin), 1], [$platform, 3]] as [$user, $expected]) {
            $this->assertSame($expected, $this->shownCount($user));
            $this->get(route($user->is($platform) ? 'admin.dashboard' : 'bid-admin.home'))->assertOk()->assertSee($expected.' held '.($expected === 1 ? 'payment' : 'payments'));
        }

        // So do the reminders (one for each district) and the daily summary.
        $this->emailOn();
        DB::table('users')->where('id', $platform->id)->update(['email' => 'local.goods@inbox.test']);
        app(ReviewReminders::class)->send();
        $reminded = Mail::sent(ReviewReminderEmail::class, fn ($mail) => $mail->hasTo('local.goods@inbox.test'))->map(fn ($mail) => $mail->count)->sort()->values()->all();
        $this->assertSame([1, 2], $reminded);
        $this->assertStringContainsString('Payments: 3 waiting, all for more than 3 days.', json_encode(app(DailySummary::class)->write(CarbonImmutable::now('America/New_York'))));
    }

    public function test_more_than_a_page_of_waiting_payments_is_paged_and_none_is_missing(): void
    {
        $ids = $this->payments('A', 60, Redemption::STATUS_UNDER_REVIEW, CarbonImmutable::now()->subDays(40));
        foreach ([$this->tenantUser('A', Role::BidAdmin), $this->signIn(Role::PlatformAdmin)] as $user) {
            $this->assertSame($ids, [...$this->listed($user), ...$this->listed($user, 2), ...$this->listed($user, 3)]);
            $this->get(route('bid-admin.dashboard'))->assertSee('60 in all, the longest wait first. Showing 1 to 25.')
                ->assertSee('waiting=3#waiting-payments-heading', false)->assertDontSee('name="waiting_page"', false);
            $this->get(route('bid-admin.dashboard', ['waiting' => 2]))->assertSee('name="waiting_page" value="2"', false);
        }
    }

    public function test_deciding_the_last_payment_on_a_page_shows_the_page_before_with_the_outcome(): void
    {
        $this->payments('A', BidAdminController::WAITING_PER_PAGE, Redemption::STATUS_UNDER_REVIEW, CarbonImmutable::now()->subDays(40));
        $last = $this->tenantIds('A')['redemption'];
        DB::table('redemptions')->where('id', $last)->update(['status' => Redemption::STATUS_UNDER_REVIEW]);
        $admin = $this->tenantUser('A', Role::BidAdmin);
        $this->assertSame([$last], $this->listed($admin, 2));

        $to = route('bid-admin.dashboard', ['waiting' => 2]).'#redemption-'.$last;
        $this->actingAs($admin)->post(route('bid-admin.approve', $last), ['reason' => 'Receipt checked with the shop.', 'waiting_page' => 2])->assertRedirect($to);
        $this->followingRedirects()->get(route('bid-admin.dashboard', ['waiting' => 2]))->assertOk()
            ->assertSee('Approved $13.00')->assertSee('data-waiting-payments="25"', false);
    }

    public function test_the_same_query_is_used_everywhere(): void
    {
        foreach (['Http/Controllers/BidAdmin/BidAdminController', 'Services/Reviews/ReviewReminders', 'Services/Alerts/DailySummary', 'Services/DemoActivity/ActivityGenerator'] as $file) {
            $code = File::get(app_path($file.'.php'));
            $this->assertStringContainsString('WaitingForAPerson::payments(', $code, $file);
            $this->assertDoesNotMatchRegularExpression("/where\('status', Redemption::STATUS_UNDER_REVIEW\)/", $code, $file);
        }
        $this->assertSame(WaitingForAPerson::summary()['held'], WaitingForAPerson::payments()->count());
        $this->assertStringContainsString('WaitingForAPerson::changes(', File::get(app_path('Http/Controllers/BidAdmin/ShopController.php')));
    }

    /** New names and addresses have their own section on Shops: all of them, oldest first, each district's own, and the home counts the same ones. */
    public function test_waiting_names_and_addresses_are_listed_oldest_first_and_counted_on_the_home(): void
    {
        [$a, $b] = [$this->tenantIds('A'), $this->tenantIds('B')];
        $shops = $this->copies('merchants', $a['merchant'], 30, fn (int $i) => ['name' => 'Aardvark example '.$i, 'user_id' => null, 'stripe_account_id' => null]);
        $new = $this->copies('merchant_change_requests', $a['merchantChangeRequest'], 30, fn (int $i) => ['merchant_id' => $shops[$i], 'created_at' => now()->subMinutes(60 - $i), 'updated_at' => now()]);
        DB::table('merchant_change_requests')->where('id', $a['merchantChangeRequest'])->update(['created_at' => now()->subDays(30)]);
        DB::table('merchant_change_requests')->where('id', $b['merchantChangeRequest'])->update(['created_at' => now()->subDays(20)]);
        $platform = $this->signIn(Role::PlatformAdmin);

        foreach ([[$this->tenantUser('A', Role::BidAdmin), [$a['merchantChangeRequest'], ...$new]], [$this->tenantUser('B', Role::BidAdmin), [$b['merchantChangeRequest']]],
            [$platform, [$a['merchantChangeRequest'], $b['merchantChangeRequest'], ...$new]]] as [$user, $expected]) {
            $html = $this->actingAs($user)->get(route('bid-admin.shops'))->assertOk()->getContent();
            preg_match_all('/data-change-waiting="(\d+)"/', $html, $found);
            $this->assertSame($expected, array_map('intval', $found[1]));
            $this->assertLessThan(strpos($html, 'data-shop-row'), strpos($html, 'data-waiting-changes="'.count($expected).'"'), 'Above the table of shops');
            $home = $this->get(route($user->is($platform) ? 'admin.dashboard' : 'bid-admin.home'))->assertOk()
                ->assertSee(count($expected).' new shop '.(count($expected) === 1 ? 'name or address' : 'names or addresses'))
                ->assertSee(route('bid-admin.shops').'#waiting-changes-heading', false)->getContent();
            $this->assertStringContainsString('data-waiting-overdue', $home);
        }
    }

    /** @return array<string, array{string}> */
    public static function otherQueues(): array
    {
        return ['corrections' => ['corrections'], 'merchant applications' => ['applications'], 'employer applications' => ['employers'],
            'shop checks' => ['checks'], 'name and address changes' => ['changes']];
    }

    /** Each other queue: one old waiting item behind 150 newer finished ones. */
    #[DataProvider('otherQueues')]
    public function test_the_other_queues_never_lose_an_old_waiting_item(string $queue): void
    {
        $ids = $this->tenantIds('A');
        $old = now()->subDays(60);
        $new = fn (array $more) => fn (int $i) => [...$more, 'created_at' => now()->subMinutes($i), 'updated_at' => now()->subMinutes($i)];
        [$route, $see, $who] = match ($queue) {
            'corrections' => (function () use ($ids, $old, $new) {
                DB::table('corrections')->where('id', $ids['correction'])->update(['created_at' => $old, 'updated_at' => $old]);
                $this->copies('corrections', $ids['correction'], 150, $new(['status' => 'rejected', 'open_key' => null, 'note' => 'Finished one', 'decision_reason' => 'No.']));

                return ['bid-admin.corrections', self::MARKER_A.' correction note', [Role::BidAdmin, Role::PlatformAdmin]];
            })(),
            'applications' => (function () use ($ids, $old, $new) {
                DB::table('merchant_applications')->where('id', $ids['application'])->update(['created_at' => $old]);
                $this->copies('merchant_applications', $ids['application'], 150, fn (int $i) => [...$new(['status' => 'declined', 'business_name' => 'Finished one'])($i), 'status_token_hash' => hash('sha256', 'example'.$i)]);

                return ['bid-admin.applications', self::MARKER_A.' Bakery', [Role::BidAdmin, Role::PlatformAdmin]];
            })(),
            'employers' => (function () use ($ids, $old, $new) {
                DB::table('employer_applications')->where('id', $ids['employerApplication'])->update(['created_at' => $old]);
                $this->copies('employer_applications', $ids['employerApplication'], 150, fn (int $i) => [...$new(['status' => 'declined', 'organization_name' => 'Finished one'])($i), 'status_token_hash' => hash('sha256', 'example'.$i)]);

                return ['bid-admin.employer-applications', self::MARKER_A.' Employer Applicant', [Role::BidAdmin, Role::PlatformAdmin]];
            })(),
            'checks' => (function () use ($old) {
                $shop = Merchant::where('name', self::MARKER_A.' Shop')->firstOrFail();
                DB::table('merchants')->where('id', $shop->id)->update(['confirmation_needed_at' => $old]);
                $other = Merchant::where('name', self::MARKER_B.' Cafe')->firstOrFail();
                foreach (range(1, 150) as $i) {
                    MerchantStatusChange::create(['merchant_id' => $other->id, 'action' => MerchantStatusChange::CONFIRMED, 'reason' => 'Finished one', 'changed_by_user_id' => $this->signIn(Role::PlatformAdmin)->id]);
                }

                return ['admin.shop-checks', self::MARKER_A.' Shop', [Role::PlatformAdmin]];
            })(),
            'changes' => (function () use ($ids, $old, $new) {
                DB::table('merchant_change_requests')->where('id', $ids['merchantChangeRequest'])->update(['created_at' => $old]);
                $shops = $this->copies('merchants', $ids['merchant'], 150, fn (int $i) => [...$new(['name' => 'Another shop '.$i])($i), 'user_id' => null, 'stripe_account_id' => null]);
                $this->copies('merchant_change_requests', $ids['merchantChangeRequest'], 150, fn (int $i) => [...$new(['status' => 'declined'])($i), 'merchant_id' => $shops[$i]]);

                return ['bid-admin.shops', 'data-change-waiting', [Role::BidAdmin, Role::PlatformAdmin]];
            })(),
        };
        foreach ($who as $role) {
            $user = $role === Role::BidAdmin ? $this->tenantUser('A', $role) : $this->signIn($role);
            $this->assertStringContainsString($see, $this->actingAs($user)->get(route($route))->assertOk()->getContent());
        }
    }
}
