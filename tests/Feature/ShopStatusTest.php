<?php

namespace Tests\Feature;

use App\Enums\DenialReason;
use App\Enums\Role;
use App\Models\AdminAuditEvent;
use App\Models\CreditLedgerEntry;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\MerchantStatusChange;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\Districts\DistrictRules;
use App\Services\Districts\ShopNotTakingSales;
use App\Services\Districts\ShopStatus;
use App\Services\PayCodes;
use App\Services\Payments\MerchantPayouts;
use App\Services\RedemptionReviewService;
use App\Services\RedemptionService;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SetsPaymentLimits;
use Tests\Concerns\TwoTenants;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Suspending, reopening and closing a shop, and pausing its payouts (ADR
 * 0058): no new sale from that moment, and not one cent of what it is owed
 * lost, moved or paid twice.
 */
class ShopStatusTest extends TestCase
{
    use MakesCorrections;
    use MakesDashboardRefunds;
    use MakesStripeChanges;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use SetsPaymentLimits;
    use TwoTenants;
    use UsesFakeStripe;

    private const WHY = 'Example: the shop moved out of the district.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->highPaymentLimits();
        $this->withoutSeededCorrections();
        $this->fakeStripe();
        $this->onboard();
        $this->newEmployer();
    }

    private function changes(): ShopStatus
    {
        return app(ShopStatus::class);
    }

    private function shop(): Merchant
    {
        return $this->farragut();
    }

    /** Every ledger line since the example began: [whose account, what, cents]. @return list<array{string, string, int}> */
    private function lines(): array
    {
        return CreditLedgerEntry::where('id', '>', $this->firstLine)->orderBy('id')->get()->map(fn (CreditLedgerEntry $l) => [
            $l->employee_id ? 'employee' : ($l->employer_id ? 'employer' : ($l->merchant_id ? 'shop' : 'Local Goods')), $l->type, $l->amount_cents,
        ])->all();
    }

    /** @return array{employer: int, employee: int, shop: int, sent: int} cents; the shop's is its Stripe part only */
    private function balances(): array
    {
        return ['employer' => $this->acme->fresh()->balanceCents(), 'employee' => $this->employee()->balanceCents(),
            'shop' => $this->shop()->owedViaStripeCents(), 'sent' => array_sum(array_column($this->stripe->transfers, 'amount'))];
    }

    /** The AI answers, and $meanwhile happens before the answer is used. */
    private function whileTheAiAnswers(callable $meanwhile): void
    {
        $this->app->instance(ClaudeClient::class, new FakeClaudeClient(function () use ($meanwhile) {
            $meanwhile();

            return json_encode(['risk_score' => 5, 'decision' => 'clear', 'explanation' => 'Looks like a normal purchase.']);
        }));
    }

    /**
     * The worked example. $100 bought and given. Sale A, $20: earned, and
     * Stripe refused the transfer, so it is owed. Sale B, $30: held for a
     * person. Then the shop is suspended while sale C, $10, is with the AI.
     *
     * @return array{MerchantPayout, Redemption}
     */
    private function suspendedWithEverythingOpen(): array
    {
        $this->buy(10000);
        $this->give(10000);

        $this->stripe->transferFailures = [['Stripe says the platform balance is too low for this transfer yet.', true]];
        $a = $this->spend(2000);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(80, 'hold', 'Unusual for this employee.'));
        $b = app(RedemptionService::class)->redeem($this->employee(), $this->shop(), 3000);
        $this->assertSame(['employer' => 0, 'employee' => 5000, 'shop' => 2000, 'sent' => 0], $this->balances());

        $before = [$this->lines(), Redemption::count()];
        $this->whileTheAiAnswers(fn () => $this->changes()->suspend($this->shop(), $this->admin(), self::WHY));
        try {
            app(RedemptionService::class)->redeem($this->employee(), $this->shop(), 1000);
            $this->fail('Sale C went through.');
        } catch (ShopNotTakingSales $e) {
            $this->assertSame([DistrictRules::NOT_TAKING_SALES], $e->errors()['merchant_id']);
        }
        $this->assertSame($before, [$this->lines(), Redemption::count()], 'Suspending, and sale C, wrote nothing');
        $this->assertSame(['employer' => 0, 'employee' => 5000, 'shop' => 2000, 'sent' => 0], $this->balances());
        $this->assertEverythingMatches();

        return [$a->stripePayout->fresh(), $b->fresh()];
    }

    private const LINES_BEFORE = [
        ['employer', 'purchase', 10000],
        ['employer', 'allocation_out', -10000],
        ['employee', 'allowance', 10000],
        ['employee', 'redemption', -2000],      // sale A
        ['shop', 'merchant_earned', 2000],
        ['employee', 'redemption', -3000],      // sale B, set aside
    ];

    public function test_worked_example_every_ledger_line(): void
    {
        [$a, $b] = $this->suspendedWithEverythingOpen();
        $this->assertEqualsCanonicalizing(self::LINES_BEFORE, $this->lines());

        // Sale A is owed, and paid while the shop is suspended.
        $this->travel(1)->minutes();
        app(MerchantPayouts::class)->send($this->shop());
        $this->assertSame(MerchantPayout::STATUS_SENT, $a->fresh()->status);
        $this->assertSame(['employer' => 0, 'employee' => 5000, 'shop' => 0, 'sent' => 2000], $this->balances());

        // Sale B was made before: a person still approves it, and it is paid.
        app(RedemptionReviewService::class)->approve($b, $this->admin(), 'Example: a normal purchase.');
        $this->assertSame(['employer' => 0, 'employee' => 5000, 'shop' => 0, 'sent' => 5000], $this->balances());

        // Again, and after opening again: nothing is sent twice.
        app(MerchantPayouts::class)->send($this->shop());
        $this->changes()->reopen($this->shop(), $this->admin(), 'Example: it is back.');
        app(MerchantPayouts::class)->send($this->shop());
        $this->assertSame([2000, 3000], array_column($this->stripe->transfers, 'amount'));

        $this->assertEqualsCanonicalizing([...self::LINES_BEFORE,
            ['shop', 'payout', -2000],              // A paid
            ['employee', 'review_approved', 0],     // B approved
            ['shop', 'merchant_earned', 3000],
            ['shop', 'payout', -3000],              // B paid
        ], $this->lines());
        $this->assertSame(10000, 5000 + 5000, 'All $100: $50 with the employee, $50 with the shop');
        $this->assertLedgerInvariant();
        $this->assertEverythingMatches();
    }

    public function test_worked_example_when_the_held_payment_is_denied(): void
    {
        [, $b] = $this->suspendedWithEverythingOpen();
        app(RedemptionReviewService::class)->deny($b, $this->admin(), 'Example: no purchase happened.', DenialReason::NoPurchase);
        app(MerchantPayouts::class)->send($this->shop());

        $this->assertSame(['employer' => 0, 'employee' => 8000, 'shop' => 0, 'sent' => 2000], $this->balances());
        $this->assertEverythingMatches();
    }

    public function test_worked_example_with_payouts_paused_too(): void
    {
        [$a, $b] = $this->suspendedWithEverythingOpen();
        $this->changes()->pausePayouts($this->shop(), $this->admin(), 'Example: we are asking the shop about it.');
        $this->travel(1)->minutes();
        app(RedemptionReviewService::class)->approve($b, $this->admin(), 'Example: a normal purchase.');
        app(MerchantPayouts::class)->send($this->shop());

        // Nothing is sent; all $50 is written down as owed.
        $this->assertSame(['employer' => 0, 'employee' => 5000, 'shop' => 5000, 'sent' => 0], $this->balances());
        $this->assertSame(ShopStatus::PAYOUT_WAITS, $a->fresh()->failure_reason);
        $this->assertEverythingMatches();

        // Started again, still suspended: each is sent once.
        $this->changes()->resumePayouts($this->shop(), $this->admin(), 'Example: it is sorted out.');
        app(MerchantPayouts::class)->send($this->shop());
        $this->assertSame([2000, 3000], array_column($this->stripe->transfers, 'amount'));
        $this->assertSame(['employer' => 0, 'employee' => 5000, 'shop' => 0, 'sent' => 5000], $this->balances());
        $this->assertEverythingMatches();
    }

    public function test_a_pay_code_at_the_counter_stops_and_both_sides_read_why(): void
    {
        $this->buy(10000);
        $this->give(10000);
        $employee = $this->employee();
        $login = User::factory()->role(Role::Employee)->create();
        $employee->forceFill(['user_id' => $login->id])->save();

        // Open when the shop is suspended: cancelled.
        $open = app(PayCodes::class)->issue($employee, $this->shop(), 1000);
        $this->changes()->suspend($this->shop(), $this->admin(), self::WHY);
        $this->assertSame([PayCode::STATUS_CANCELLED, PayCode::BY_SHOP_STOPPED], [$open->fresh()->status, $open->fresh()->cancelled_by]);
        $this->actingAs($login)->get(route('pay', ['pay_code' => $open->id]))->assertOk()
            ->assertSee('taking Local Goods credits, so your pay code was cancelled. Your credits are still yours.', false)->assertDontSee(self::WHY);

        // No new code.
        $this->from('/wallet')->post(route('employee.pay-code.store'), ['pay_merchant_id' => $this->shop()->id, 'amount' => '10.00'])
            ->assertSessionHasErrors(['pay_merchant_id' => DistrictRules::NOT_TAKING_SALES], null, 'payCode');
        $this->changes()->reopen($this->shop(), $this->admin(), 'Example: it is back.');

        // Suspended while the shop's confirm is being checked: not "not enough credits".
        $code = app(PayCodes::class)->issue($employee, $this->shop(), 1000);
        $this->whileTheAiAnswers(fn () => $this->changes()->suspend($this->shop(), $this->admin(), self::WHY.' Again.'));
        try {
            app(PayCodes::class)->confirm($code, $this->shop());
            $this->fail('It was confirmed.');
        } catch (ValidationException $e) {
            $this->assertSame([PayCodes::SHOP_NOT_TAKING_SALES], $e->errors()['pay_code']);
        }
        $this->assertSame([PayCode::STATUS_CANCELLED, PayCode::BY_SHOP_STOPPED, null], [$code->fresh()->status, $code->fresh()->cancelled_by, $code->fresh()->redemption_id]);
        $this->assertSame(10000, $this->employee()->balanceCents());
    }

    public function test_an_employee_with_the_page_open_gets_a_clear_message(): void
    {
        $this->give($this->buy(10000)->amount_cents);
        $login = User::factory()->role(Role::Employee)->create();
        $this->employee()->forceFill(['user_id' => $login->id])->save();
        $this->changes()->suspend($this->shop(), $this->admin(), self::WHY);

        $this->actingAs($login)->from('/wallet')->followingRedirects()->post(route('employee.redeem'), ['merchant_id' => $this->shop()->id, 'amount' => '10.00'])
            ->assertSee(DistrictRules::NOT_TAKING_SALES)->assertDontSee(self::WHY);
        $this->actingAs($login)->from('/wallet')->followingRedirects()->post(route('employee.pay-code.store'), ['pay_merchant_id' => $this->shop()->id, 'amount' => '10.00'])
            ->assertSee(DistrictRules::NOT_TAKING_SALES)->assertDontSee(self::WHY);
        foreach (['/explore', '/pay'] as $page) {
            $this->assertStringNotContainsString('/shops/'.$this->shop()->id, $this->get($page)->assertOk()->getContent(), 'Gone from the list');
        }
        $this->get('/shops/'.$this->shop()->id)->assertNotFound()->assertDontSee('Farragut Grind')->assertDontSee(self::WHY);
        $this->assertStringNotContainsString('Farragut Grind', $this->get('/district')->getContent(), 'And from the map');
        $this->assertSame(10000, $this->employee()->balanceCents());
    }

    public function test_the_shop_reads_the_reason_and_still_sees_its_records(): void
    {
        $this->changes()->suspend($this->shop(), $this->admin(), self::WHY);
        $this->changes()->pausePayouts($this->shop(), $this->admin(), 'Example: we are checking.');
        $this->signIn(Role::Merchant);

        $this->get('/merchant')->assertOk()->assertSee('Your shop is suspended.')->assertSee(self::WHY)->assertSee('Payouts to you are paused.')
            ->assertSee('Example: we are checking.')->assertSee('data-no-payments', false)->assertDontSee('Check code');
        $this->get(route('merchant.redemptions.csv'))->assertOk();
    }

    public function test_closing_is_for_good_and_what_is_owed_is_still_paid(): void
    {
        [$a] = $this->suspendedWithEverythingOpen();
        $this->changes()->close($this->shop(), $this->admin(), 'Example: a new owner.');
        $this->travel(1)->minutes();
        app(MerchantPayouts::class)->send($this->shop());

        $this->assertSame(MerchantPayout::STATUS_SENT, $a->fresh()->status);
        $this->assertSame('Closed', $this->shop()->statusLabel());
        foreach (['suspend', 'reopen', 'close'] as $step) {
            $this->assertRefused(fn () => $this->changes()->$step($this->shop(), $this->admin(), 'Example reason.'), ShopStatus::CLOSED);
        }
        $this->expectException(ShopNotTakingSales::class);
        DistrictRules::ensureRedeemable($this->employee(), $this->shop());
    }

    public function test_a_step_that_doesnt_fit_changes_nothing(): void
    {
        $admin = $this->admin();
        $this->assertRefused(fn () => $this->changes()->reopen($this->shop(), $admin, 'Example reason.'), ShopStatus::NOT_SUSPENDED);
        $this->assertRefused(fn () => $this->changes()->resumePayouts($this->shop(), $admin, 'Example reason.'), ShopStatus::NOT_PAUSED);
        $this->assertRefused(fn () => $this->changes()->suspend($this->shop(), $admin, 'no'), 'at least 5');
        $this->assertSame(0, MerchantStatusChange::count());
        $this->changes()->suspend($this->shop(), $admin, self::WHY);
        $this->assertRefused(fn () => $this->changes()->suspend($this->shop(), $admin, 'Another reason.'), ShopStatus::ALREADY_SUSPENDED);
        $this->assertSame(1, MerchantStatusChange::count());
        $this->assertSame(1, AdminAuditEvent::where('action', 'shop_suspended')->count());
    }

    public function test_the_page_asks_for_a_reason_and_the_password_and_does_it_once(): void
    {
        $this->signIn(Role::PlatformAdmin);
        $url = route('bid-admin.shops.suspend', $this->shop());
        $this->get(route('bid-admin.shops'))->assertOk()->assertSee('Farragut Grind');
        $this->get(route('bid-admin.shops.show', $this->shop()))->assertOk()->assertSee('Suspend this shop')->assertSee('Pause payouts')->assertSee('Close this shop for good');

        $this->post($url, ['reason' => ''])->assertSessionHasErrors('reason', null, 'suspend');
        $this->post($url, ['reason' => self::WHY])->assertOk()->assertSee('data-confirm-page', false)->assertSee('type="password"', false);
        $this->assertNull($this->shop()->suspended_at);
        foreach ([1, 2] as $time) {
            $this->post($url, ['reason' => self::WHY, 'confirmed' => Confirmations::SUSPEND_SHOP])->assertSessionHas('status');
        }
        $this->assertNotNull($this->shop()->suspended_at);
        $this->assertSame(1, MerchantStatusChange::count());
        $this->get(route('bid-admin.shops.show', $this->shop()))->assertSee('Open it again')->assertSee(self::WHY)->assertDontSee('id="suspend-reason"', false);
    }

    public function test_a_bid_admin_changes_only_its_own_districts_shops_and_never_payouts(): void
    {
        $this->buildTwoTenants();
        $bid = $this->tenantUser('A', Role::BidAdmin);
        $mine = Merchant::findOrFail($this->tenantIds('A')['merchant']);
        $theirs = Merchant::findOrFail($this->tenantIds('B')['merchant']);

        $this->actingAs($bid)->get(route('bid-admin.shops.show', $mine))->assertOk()->assertDontSee('Pause payouts');
        $this->get(route('bid-admin.shops.show', $theirs))->assertNotFound();
        $this->get(route('bid-admin.shops'))->assertOk()->assertDontSee('data-shop-row="'.$theirs->id.'"', false);
        $this->post(route('bid-admin.shops.suspend', $theirs), ['reason' => self::WHY, 'confirmed' => Confirmations::SUSPEND_SHOP])->assertNotFound();
        $this->post(route('bid-admin.shops.pause-payouts', $mine), ['reason' => self::WHY, 'confirmed' => Confirmations::PAUSE_PAYOUTS])->assertForbidden();
        $this->post(route('bid-admin.shops.close', $mine), ['reason' => self::WHY, 'confirmed' => Confirmations::CLOSE_SHOP])->assertForbidden();
        $this->post(route('bid-admin.shops.suspend', $mine), ['reason' => self::WHY, 'confirmed' => Confirmations::SUSPEND_SHOP])->assertSessionHas('status');
        $this->assertSame([true, false], [$mine->fresh()->suspended_at !== null, $theirs->fresh()->suspended_at !== null]);

        $this->expectException(LogicException::class);
        $this->changes()->suspend($theirs, $bid, self::WHY);
    }

    public function test_the_shared_demo_login_and_judges_only_look(): void
    {
        $demo = $this->signIn(Role::BidAdmin);
        $demo->forceFill(['email' => config('demo.accounts.bid_admin.email')])->save();
        $this->actingAs($demo)->get(route('bid-admin.shops.show', $this->shop()))->assertOk()->assertSee(ShopStatus::SHARED_LOGIN);
        $this->post(route('bid-admin.shops.suspend', $this->shop()), ['reason' => self::WHY, 'confirmed' => Confirmations::SUSPEND_SHOP])->assertSessionHas('error', ShopStatus::SHARED_LOGIN);

        DB::table('merchants')->where('id', $this->shop()->id)->update(['legal_name' => 'Example Person', 'licence_number' => '400312345678']);
        $this->signIn(Role::Judge);
        $this->get(route('bid-admin.shops.show', $this->shop()))->assertOk()->assertSee('Read-only.')->assertDontSee('Example Person')->assertDontSee('400312345678');
        $this->assertNull($this->shop()->suspended_at);
        $this->expectException(InvalidArgumentException::class);
        $this->changes()->suspend($this->shop(), $demo, self::WHY);
    }
}
