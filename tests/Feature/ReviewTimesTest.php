<?php

namespace Tests\Feature;

use App\Enums\DenialReason;
use App\Enums\Role;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\PayCodes;
use App\Services\RedemptionReviewService;
use App\Services\Reviews\PaymentDecisions;
use App\Support\ReviewTimes;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/** ADR 0059, steps 6 and 7: how long a review usually takes, and being told on screen when it is decided. */
class ReviewTimesTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate;

    private User $employeeLogin;

    private User $shopLogin;

    private Merchant $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->freezeTime();
        $this->seed(DatabaseSeeder::class);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(88, 'hold'));
        $this->employeeLogin = $this->signIn(Role::Employee);
        $this->shopLogin = $this->signIn(Role::Merchant);
        $this->shop = Merchant::where('user_id', $this->shopLogin->id)->firstOrFail();
    }

    private function waiting(int $cents = 100): Redemption
    {
        $employee = Employee::where('user_id', $this->employeeLogin->id)->firstOrFail();

        return app(PayCodes::class)->confirm(app(PayCodes::class)->issue($employee, $this->shop, $cents), $this->shop);
    }

    /** A real decision that took this long. */
    private function decidedAfter(int $minutes, string $how = 'approve'): Redemption
    {
        $payment = $this->waiting();
        DB::table('redemptions')->where('id', $payment->id)->update(['created_at' => now()->subMinutes($minutes)]);
        $reviews = app(RedemptionReviewService::class);
        match ($how) {
            'approve' => $reviews->approve($payment->fresh(), $this->signIn(Role::BidAdmin), 'Checked with the shop.'),
            'deny' => $reviews->deny($payment->fresh(), $this->signIn(Role::BidAdmin), 'Checked with the shop.', DenialReason::NoPurchase),
            'cancel' => $reviews->cancel($payment->fresh(), $this->shopLogin),
        };

        return $payment->fresh();
    }

    private function usual(): ?int
    {
        return (new ReviewTimes)->usualMinutes($this->shop->district_id);
    }

    public function test_the_middle_time_needs_ten_real_decisions(): void
    {
        foreach ([10, 20, 30, 40, 50, 60, 70, 80] as $minutes) {
            $this->decidedAfter($minutes);
        }
        $this->decidedAfter(90, 'deny');
        $this->assertNull($this->usual());
        // None of these are a real review of a real payment.
        $this->decidedAfter(1, 'cancel');
        $seeded = $this->decidedAfter(5000);
        DB::table('redemptions')->where('id', $seeded->id)->update(['scored_by' => 'seed']);
        DB::table('redemption_decisions')->where('redemption_id', $this->decidedAfter(5000)->id)->update(['backfilled' => true]);
        DB::table('redemption_decisions')->where('redemption_id', $this->decidedAfter(5000)->id)->update(['decided_at' => now()->subDays(91)]);
        $this->assertNull($this->usual());

        $this->decidedAfter(6000);
        $this->assertSame(55, $this->usual());
        $this->assertNull((new ReviewTimes)->usualMinutes(null));
        $this->assertNull((new ReviewTimes)->usualMinutes($this->shop->district_id + 1), "another district's reviews say nothing about this one");
    }

    public function test_every_waiting_payment_shows_its_wait_and_the_usual_time_to_all_three(): void
    {
        $payment = $this->waiting(850);
        $see = function (string $line) use ($payment) {
            $this->app->forgetScopedInstances();
            $this->actingAs($this->employeeLogin)->withSession(['redemption_id' => $payment->id])->get(route('employee.wallet'))->assertOk()->assertSee($line);
            $this->actingAs($this->shopLogin)->get(route('merchant.dashboard'))->assertOk()->assertSee($line);
            $this->actingAs($this->signIn(Role::BidAdmin))->get(route('bid-admin.dashboard'))->assertOk()->assertSee($line);
        };
        $see('Waiting less than a minute. Usual review time: not enough reviews yet.');
        foreach (range(1, 10) as $i) {
            $this->decidedAfter(120);
        }
        $this->travel(30)->minutes();
        $see('Waiting 30 minutes. Usual review time: about 2 hours.');
        $this->travel(3)->hours();
        $see('Waiting 3 hours. Usual review time: about 2 hours. '.ReviewTimes::LONGER);
    }

    public function test_the_words_are_rounded(): void
    {
        foreach ([0 => 'under 5 minutes', 5 => 'about 5 minutes', 23 => 'about 25 minutes', 57 => 'about 55 minutes', 58 => 'about 1 hour', 170 => 'about 3 hours', 1409 => 'about 23 hours', 1410 => 'about 1 day', 4000 => 'about 3 days'] as $minutes => $words) {
            $this->assertSame($words, ReviewTimes::words($minutes));
        }
    }

    public function test_a_district_with_no_bid_partner_says_local_goods_decides(): void
    {
        $payment = $this->waiting(850);
        DB::table('bids')->where('district_id', $this->shop->district_id)->update(['district_id' => null]);
        $this->app->forgetScopedInstances();

        $this->actingAs($this->employeeLogin)->withSession(['redemption_id' => $payment->id])->get(route('employee.wallet'))
            ->assertOk()->assertSee('A person at Local Goods will decide.');
    }

    public function test_an_open_page_is_told_once_and_the_list_keeps_it_for_seven_days(): void
    {
        $payment = $this->waiting(850);
        $wallet = $this->actingAs($this->employeeLogin)->get(route('employee.wallet'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/data-decisions-after="(\d+)" data-decisions-scope="live"/', $wallet, $at));
        $ask = fn (User $who, string $route, int $after) => $this->actingAs($who)->getJson(route($route, ['after' => $after, 'scope' => 'live']))->assertOk();
        $ask($this->employeeLogin, 'employee.decisions', (int) $at[1])->assertJson(['count' => 0, 'text' => null]);

        app(RedemptionReviewService::class)->approve($payment, $this->signIn(Role::BidAdmin), 'DECIDERS-ONLY words.');
        $mine = 'Farragut Grind, $8.50: Approved. You used $8.50 of your credits at Farragut Grind.';
        $theirs = '$8.50 from J.R.: Approved. You\'re owed it on Local Goods. If you held the order, you can hand it over now.';
        $latest = $ask($this->employeeLogin, 'employee.decisions', (int) $at[1])->assertJson(['count' => 1, 'text' => $mine])->json('latest');
        $ask($this->employeeLogin, 'employee.decisions', $latest)->assertJson(['count' => 0, 'text' => null]);
        $ask($this->shopLogin, 'merchant.decisions', 0)->assertJson(['count' => 1, 'text' => $theirs]);

        $this->actingAs($this->employeeLogin)->get(route('employee.wallet'))->assertSee('Decided recently')->assertSee($mine)->assertDontSee('data-decisions-url', false);
        $this->actingAs($this->shopLogin)->get(route('merchant.dashboard'))->assertSee('Decided recently')->assertSee($theirs)->assertSee('data-decisions-url', false);
        $this->travel(8)->days();
        $this->actingAs($this->employeeLogin)->get(route('employee.wallet'))->assertDontSee('Decided recently');
    }

    public function test_only_your_own_decisions_and_only_from_the_same_database(): void
    {
        $payment = $this->waiting(850);
        app(RedemptionReviewService::class)->deny($payment, $this->signIn(Role::BidAdmin), 'Not a purchase.', DenialReason::SuspectedAbuse);

        $other = Employee::where('id', '!=', $payment->employee_id)->orderBy('id')->firstOrFail();
        $this->assertSame(0, PaymentDecisions::ofEmployee($other)->since(0, 'live')['count']);
        $this->assertSame(0, PaymentDecisions::ofEmployee($payment->employee)->since(0, 'sb-0123456789abcdef')['count']);
        $mine = PaymentDecisions::ofEmployee($payment->employee)->since(0, 'live');
        $this->assertSame('Farragut Grind, $8.50: Not approved. The shop wasn\'t paid. $8.50 went back to your employer.', $mine['text']);
        $this->actingAs($this->signIn(Role::EmployerAdmin))->getJson(route('merchant.decisions', ['after' => 0, 'scope' => 'live']))->assertForbidden();
        // A shop isn't told about its own cancel.
        app(RedemptionReviewService::class)->cancel($this->waiting(200), $this->shopLogin);
        $this->assertSame(1, PaymentDecisions::ofMerchant($this->shop)->since(0, 'live')['count']);
    }
}
