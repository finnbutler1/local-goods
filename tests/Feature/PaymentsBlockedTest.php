<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\OperatingSweep;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\Corrections\CorrectionDecisions;
use App\Services\CreditLedger;
use App\Services\Payments\MerchantPayouts;
use App\Services\Payments\OperatingSweeps;
use App\Services\Payments\PaymentsBlocked;
use App\Services\Payments\StripeFunding;
use App\Services\RedemptionReviewService;
use App\Services\RedemptionService;
use App\Services\Solvency\SolvencyCheck;
use App\Services\Solvency\SolvencyGuard;
use App\Support\Confirmations;
use App\Support\ProductionConfig;
use App\Support\StripeMode;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BlocksPayments;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SetsPaymentLimits;
use Tests\Concerns\UsesFakeStripe;
use Tests\Concerns\UsesSandboxes;
use Tests\Fakes\FakeClaudeClient;
use Tests\Support\AccessibilityAudit;
use Tests\TestCase;

/**
 * Payments are blocked, never simulated, when the Stripe settings are missing,
 * incomplete or live (ADR 0051), except with no keys at all on Finn's computer,
 * in tests, or in a sandbox. Otherwise buying credits would be free.
 */
class PaymentsBlockedTest extends TestCase
{
    use BlocksPayments;
    use MakesCorrections;
    use MakesDashboardRefunds;
    use MakesStripeChanges;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use SetsPaymentLimits;
    use UsesFakeStripe;
    use UsesSandboxes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->highPaymentLimits(); // not about the automatic limit (ADR 0053): these payments are over it
        $this->withoutSeededCorrections();
        $this->fakeStripe();
        $this->onboard();
        $this->newEmployer();
    }

    // The state

    #[DataProvider('wrongKeysOnly')]
    public function test_wrong_keys_are_blocked_in_production_and_on_a_computer_unless_there_are_none(array $keys): void
    {
        $this->onProduction($keys);
        $this->assertSame([true, false, false, StripeMode::BLOCKED], [StripeMode::blocked(), StripeMode::active(), StripeMode::simulated(), StripeMode::current()]);
        $this->assertStringContainsString('blocked', (string) StripeMode::problem());

        foreach (['local', 'testing'] as $env) {
            config(['app.env' => $env]);
            $this->assertSame($keys === self::NONE ? StripeMode::SIMULATED : StripeMode::BLOCKED, StripeMode::current(), $env);
        }
    }

    public function test_full_test_keys_are_stripe_test_mode_everywhere(): void
    {
        foreach (['production', 'local', 'testing', '', null] as $env) {
            $this->stripeSettings(self::FULL);
            config(['app.env' => $env]);
            $this->assertSame(StripeMode::STRIPE, StripeMode::current());
        }
    }

    public function test_an_unknown_environment_is_blocked(): void
    {
        $this->stripeSettings(self::NONE);
        foreach ([null, '', 'staging', 'Production', 'Local', 'prod', 'ci'] as $env) {
            config(['app.env' => $env]);
            $this->assertTrue(StripeMode::blocked(), var_export($env, true));
        }

        // The two places Laravel keeps it disagree: not certain, so blocked.
        config(['app.env' => 'local']);
        $this->assertTrue(StripeMode::simulated());
        $this->app['env'] = 'production';
        $this->assertTrue(StripeMode::blocked());
        $this->app['env'] = 'testing';
    }

    // The deploy check

    #[DataProvider('wrongKeys')]
    public function test_the_deploy_check_refuses_them_and_names_the_setting_without_its_value(array $keys, array $says): void
    {
        $this->onProduction($keys);

        $problems = array_values(array_filter(ProductionConfig::problems(), fn ($p) => str_starts_with($p, 'STRIPE_')));

        $this->assertCount(count($says), $problems);
        $check = $this->artisan('app:check-production-config')->assertFailed();
        foreach ($says as $i => $text) {
            $this->assertStringStartsWith($text, $problems[$i]);
            $check->expectsOutputToContain($text);
        }
        foreach (array_filter($keys, fn ($v) => trim((string) $v) !== '') as $value) {
            $this->assertStringNotContainsString($value, implode(' ', $problems).StripeMode::problem());
            $check->doesntExpectOutputToContain($value);
        }
    }

    public function test_the_deploy_check_accepts_full_test_keys(): void
    {
        $this->onProduction(self::FULL);
        $this->assertSame([], array_filter(ProductionConfig::problems(), fn ($p) => str_starts_with($p, 'STRIPE_')));
    }

    // Buying

    #[DataProvider('wrongKeysOnly')]
    public function test_nobody_can_buy_and_nothing_is_written(array $keys): void
    {
        $this->travel(1)->minutes();
        [$pending] = $this->unpaid(4000);
        $before = $this->moneyRows();
        $this->onProduction($keys);
        $this->stripe->calls = [];

        $this->signIn(Role::EmployerAdmin);
        $this->get('/employer')->assertOk()->assertSee("Payments aren't available right now.", false)->assertDontSee('id="purchase_amount"', false)
            ->assertDontSee('simulated, no real money)')->assertDontSee('fake_not_a_real');
        $this->post(route('employer.purchases.store'), ['purchase_amount' => '40.00'])->assertRedirect()->assertSessionHas('error', PaymentsBlocked::MESSAGE);

        // The ledger itself refuses, whatever page or code asks.
        $ledger = app(CreditLedger::class);
        $this->assertRefused(fn () => $ledger->requestPurchase($this->acme, 4000, 'NO-1'), 'Nothing was charged', PaymentsBlocked::class);
        $this->assertRefused(fn () => $ledger->payPurchase($pending), 'Nothing was charged', PaymentsBlocked::class);
        $this->assertRefused(fn () => $ledger->purchase($this->acme, 4000, 'NO-2'), 'Nothing was charged', PaymentsBlocked::class);
        $this->assertSame([$before, []], [$this->moneyRows(), $this->stripe->calls]);
    }

    public function test_production_with_full_test_keys_buys_through_stripe_and_still_never_simulates(): void
    {
        $this->onProduction(self::FULL);
        $purchase = $this->buy(4000);
        $this->assertSame(CreditPurchase::STATUS_PAID, $purchase->status);

        [$pending] = $this->unpaid(1000);
        $this->assertRefused(fn () => app(CreditLedger::class)->payPurchase($pending), 'Nothing was charged', PaymentsBlocked::class);
        $this->assertRefused(fn () => app(CreditLedger::class)->purchase($this->acme, 1000, 'NO-3'), 'Nothing was charged', PaymentsBlocked::class);
    }

    public function test_a_pending_purchase_stays_pending_and_one_open_at_stripe_cant_be_cancelled(): void
    {
        $this->signIn(Role::EmployerAdmin);
        $employer = Employee::orderBy('id')->firstOrFail()->employer;
        [$open] = $this->unpaid(4000, $employer);
        $open->forceFill(['stripe_checkout_session_id' => 'cs_test_fake_open'])->save();
        [$never] = $this->unpaid(5000, $employer);
        $this->blockPayments();

        $this->post(route('employer.purchases.pay', $open))->assertRedirect()->assertSessionHas('error');
        $this->post(route('employer.purchases.cancel', $open), ['confirmed' => Confirmations::CANCEL_PURCHASE])->assertRedirect()
            ->assertSessionHas('error', fn ($e) => str_contains($e, "can't be cancelled yet"));
        $this->assertTrue($open->fresh()->isPending(), 'It could still be paid at Stripe');

        $this->post(route('employer.purchases.cancel', $never), ['confirmed' => Confirmations::CANCEL_PURCHASE])->assertRedirect();
        $this->assertTrue($never->fresh()->isCancelled(), 'Never opened at Stripe, so nobody can pay it');
        $this->assertSame(0, CreditLedgerEntry::whereIn('credit_purchase_id', [$open->id, $never->id])->count());
    }

    public function test_a_sweep_is_refused(): void
    {
        $this->feesEarned();
        $this->blockPayments();
        $this->assertRefused(fn () => app(OperatingSweeps::class)->sweep($this->admin(), 100, 'Example reason.', 500000), 'aren\'t available', PaymentsBlocked::class);
        $this->assertSame(0, OperatingSweep::count());
    }

    public function test_the_demo_seed_still_writes_its_history(): void
    {
        $this->blockPayments();
        app(SolvencyGuard::class)->paused(fn () => app(CreditLedger::class)->purchase($this->acme, 1000, 'SEEDED-1'));
        $this->assertSame(1000, $this->acme->fresh()->balanceCents());
    }

    // A sandbox

    #[DataProvider('wrongKeysOnly')]
    public function test_a_sandbox_on_the_live_site_still_simulates_whatever_the_keys(array $keys): void
    {
        $this->sandboxOnProduction($keys);
        $this->sandboxGet(route('employer.dashboard'))->assertOk()->assertDontSee('data-payments-blocked', false)->assertSee('Buy credits (simulated, no real money)');
        $this->sandboxPost(route('employer.purchases.store'), ['purchase_amount' => '40.00'])->assertSessionHasNoErrors();

        $this->assertSame(CreditPurchase::STATUS_SIMULATED, $this->insideSandbox(fn () => CreditPurchase::latest('id')->value('status')));
        $this->assertTrue(StripeMode::blocked(), 'Outside the sandbox nothing changed');
    }

    public function test_a_sandbox_with_full_live_site_keys_simulates_and_never_uses_them(): void
    {
        $this->sandboxOnProduction(self::FULL);
        $this->stripe->calls = [];
        $this->sandboxPost(route('employer.purchases.store'), ['purchase_amount' => '40.00'])->assertSessionHasNoErrors();
        $this->assertSame([CreditPurchase::STATUS_SIMULATED, []], [$this->insideSandbox(fn () => CreditPurchase::latest('id')->value('status')), $this->stripe->calls]);
    }

    // Everything else still works

    #[DataProvider('wrongKeysOnly')]
    public function test_every_role_signs_in_and_every_page_still_opens(array $keys): void
    {
        $this->onProduction($keys);
        foreach (['/', '/faq', '/security', '/privacy', '/terms', '/projection', '/login', '/eval'] as $page) {
            $this->get($page)->assertOk();
        }
        foreach ([[Role::EmployerAdmin, ['/employer']], [Role::Employee, ['/wallet']], [Role::Merchant, ['/merchant', '/merchant/menu']],
            [Role::BidAdmin, ['/bid-admin', '/bid-admin/home', '/bid-admin/participation', '/bid-admin/corrections', '/where-the-money-is']],
            [Role::PlatformAdmin, ['/admin', '/admin/reconciliation', '/where-the-money-is']]] as [$role, $pages]) {
            $this->signIn($role);
            foreach ($pages as $page) {
                $html = $this->get($page)->assertOk()->assertDontSee('fake_not_a_real')->getContent();
                $this->assertSame([], AccessibilityAudit::problems($html), $page);
            }
        }
    }

    public function test_signing_in_giving_and_spending_still_work_on_the_pages(): void
    {
        $employee = Employee::orderBy('id')->firstOrFail();
        $login = $this->signIn(Role::EmployerAdmin);
        auth()->logout();
        $login->forceFill(['password' => bcrypt('fake-password-123'), 'two_factor_recovery_codes' => encrypt('["fake-recovery-code-one"]')])->save();
        $this->blockPayments();

        $this->post('/login', ['email' => $login->email, 'password' => 'fake-password-123'])->assertRedirect(route('two-factor.login'));
        $this->post('/two-factor-challenge', ['recovery_code' => 'fake-recovery-code-one'])->assertRedirect();
        $this->assertAuthenticatedAs($login);
        $before = $employee->balanceCents();
        app(CreditLedger::class)->allocate($employee->employer, $employee, 1000);
        $this->assertSame($before + 1000, $employee->balanceCents());

        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(10, 'clear'));
        $this->signIn(Role::Employee);
        $this->post('/employee/redeem', ['merchant_id' => $this->farragut()->id, 'amount' => '5'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(MerchantPayout::STATUS_UNFUNDED, Redemption::latest('id')->firstOrFail()->stripePayout->status);
        $this->get('/shops/'.$this->farragut()->id)->assertOk()->assertSee('Payments to merchants are paused');
    }

    // Sales while blocked, and paying them later

    public function test_a_sale_stays_owed_and_is_never_called_simulated(): void
    {
        $this->simulatedCredits(5000);
        $merchant = $this->farragut();
        $simulated = $merchant->owedSimulatedCents();
        $this->blockPayments();
        $this->give(5000);
        $sale = $this->spend(5000);

        $payout = $sale->stripePayout;
        $this->assertSame([MerchantPayout::STATUS_UNFUNDED, 5000, null, null], [$payout->status, $payout->amount_cents, $payout->credit_purchase_id, $payout->idempotency_key]);
        $this->assertSame([$simulated, 5000], [$merchant->owedSimulatedCents(), $merchant->owedViaStripeCents()]);
        $this->assertNotContains(MerchantPayout::STATUS_UNFUNDED, MerchantPayout::SENDABLE_STATUSES);
        $this->assertStringNotContainsString('simulated', implode(' ', $sale->fresh()->auditTrail()));
        $this->assertTrue(app(SolvencyCheck::class)->now()->passes());

        // Keys back, but still no Stripe money: it waits, and nothing is sent.
        $this->unblockPayments();
        app(MerchantPayouts::class)->send($merchant);
        $this->signInAdmin();
        $this->post('/admin/reconciliation/retry')->assertRedirect();
        $this->assertSame([MerchantPayout::STATUS_UNFUNDED, 0], [$payout->fresh()->status, count($this->stripe->transfers)]);
    }

    public function test_a_sale_the_stripe_money_already_covers_is_matched_at_once_and_sent_when_payments_are_back(): void
    {
        $this->unblockPayments();
        $purchase = $this->buy(10000);
        $this->blockPayments();
        $this->give(4000);
        $sale = $this->spend(4000);
        $this->assertSame([MerchantPayout::STATUS_OWED, $purchase->id, 6000], [$sale->stripePayout->status, $sale->stripePayout->credit_purchase_id, $purchase->unclaimedCents()]);
        $this->assertSame([], $this->stripe->transfers);

        $this->unblockPayments();
        app(MerchantPayouts::class)->send($this->farragut());
        app(MerchantPayouts::class)->send($this->farragut());
        $this->assertSame([MerchantPayout::STATUS_SENT, 1], [$sale->stripePayout->fresh()->status, count($this->stripe->transfers)]);
        $this->assertEverythingMatches();
    }

    public function test_later_stripe_money_pays_the_waiting_sales_oldest_first_and_each_only_once(): void
    {
        [$first, $second, $third] = $this->waitingSales([3000, 4000, 2000]);
        $this->unblockPayments();

        // $70.00 pays the two oldest exactly.
        $event = $this->paidEvent(7000);
        $this->postWebhook($event)->assertOk();
        $this->assertSame(['sent', 'sent', 'unfunded'], $this->statuses([$first, $second, $third]));

        // The same event again, Retry pressed twice, and another send: nothing more leaves.
        $this->postWebhook($event)->assertOk();
        $this->signInAdmin();
        $this->post('/admin/reconciliation/retry');
        $this->post('/admin/reconciliation/retry');
        app(MerchantPayouts::class)->sendWaitingFor($this->acme->id);
        $this->assertSame([3000, 4000], array_values(array_map(fn ($t) => $t['amount'], $this->stripe->transfers)));

        $this->buy(5000);
        $this->assertSame(['sent', 'sent', 'sent'], $this->statuses([$first, $second, $third]));
        $this->assertCount(3, $this->stripe->transfers);
        $this->assertSame(3, CreditLedgerEntry::where('type', CreditLedgerEntry::TYPE_PAYOUT)->where('id', '>', $this->firstLine)->count());
        $this->assertEverythingMatches();
    }

    public function test_one_too_big_for_the_money_waits_without_holding_up_a_smaller_one(): void
    {
        [$big, $small] = $this->waitingSales([8000, 2000]);
        $this->unblockPayments();
        $this->buy(5000);
        $this->assertSame(['unfunded', 'sent'], $this->statuses([$big, $small]));
        $this->assertEverythingMatches();
    }

    public function test_another_employers_money_never_pays_for_it(): void
    {
        [$sale] = $this->waitingSales([3000]);
        $this->unblockPayments();
        $this->buy(9000, Employee::orderBy('id')->firstOrFail()->employer);
        $this->assertSame(['unfunded'], $this->statuses([$sale]));
    }

    public function test_a_waiting_sale_passes_the_fraud_gate_again_before_it_is_matched_and_before_it_is_sent(): void
    {
        [$sale, $other] = $this->waitingSales([3000, 2000]);
        $this->unblockPayments();
        // No longer cleared: the AI's own answer is a hold and no person approved it.
        Redemption::whereKey($sale->id)->update(['ai_decision' => 'hold']);
        $this->buy(9000);
        $this->assertSame(['unfunded', 'sent'], $this->statuses([$sale, $other]));

        // Matched, then the gate shuts before it is sent.
        Redemption::whereKey($sale->id)->update(['ai_decision' => 'clear']);
        $this->assertSame([$this->farragut()->id], app(StripeFunding::class)->fundWaiting($this->acme->id));
        Redemption::whereKey($sale->id)->update(['ai_decision' => 'hold']);
        app(MerchantPayouts::class)->send($this->farragut());
        $this->assertSame([['failed'], 1], [$this->statuses([$sale]), count($this->stripe->transfers)]);
        $this->assertStringContainsString('gate', $sale->stripePayout->fresh()->failure_reason);
    }

    public function test_a_waiting_sale_passes_the_solvency_check_before_it_is_sent(): void
    {
        [$sale] = $this->waitingSales([3000]);
        $this->unblockPayments();
        $merchant = $this->farragut();
        $merchant->forceFill(['stripe_transfers_active' => false])->save();
        $this->buy(3000);
        $this->assertSame(['owed'], $this->statuses([$sale]));
        $merchant->forceFill(['stripe_transfers_active' => true])->save();
        // Someone is promised money that isn't there: every transfer is refused until that is sorted out.
        CreditLedgerEntry::create(['merchant_id' => Merchant::orderByDesc('id')->firstOrFail()->id, 'amount_cents' => 100, 'type' => CreditLedgerEntry::TYPE_MERCHANT_EARNED, 'description' => 'Synthetic test line', 'created_at' => now()]);
        app(MerchantPayouts::class)->send($merchant);
        $this->assertSame([['owed'], 0], [$this->statuses([$sale]), count($this->stripe->transfers)]);
        $this->assertStringContainsString('less money than it has promised', $sale->stripePayout->fresh()->failure_reason);
    }

    public function test_a_held_sale_is_not_owed_until_a_person_approves_it(): void
    {
        $this->simulatedCredits(3000);
        $this->blockPayments();
        $this->give(3000);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(91, 'hold', 'Round number.'));
        $held = app(RedemptionService::class)->redeem($this->employee(), $this->farragut(), 3000);
        $this->assertNull($held->stripePayout);

        app(RedemptionReviewService::class)->approve($held, $this->admin(), 'Checked with the shop.');
        $this->assertSame(['unfunded'], $this->statuses([$held]));
        $this->unblockPayments();
        $this->buy(3000);
        $this->assertSame(['sent'], $this->statuses([$held]));
    }

    public function test_a_refund_of_a_waiting_sale_waits_and_nothing_is_simulated(): void
    {
        [$sale] = $this->waitingSales([3000]);
        $before = $this->moneyRows();
        $this->assertRefused(fn () => app(CorrectionDecisions::class)->approveRedemptionRefund($this->refundRequest($sale), $this->admin(), 'Refund.', [], 1000), 'no Stripe money to pay it from yet');
        $this->assertSame($before, $this->moneyRows());
    }

    // Admin Home

    #[DataProvider('wrongKeys')]
    public function test_admin_home_warns_and_names_the_settings(array $keys, array $says): void
    {
        [$sale] = $this->waitingSales([3000]);
        $this->onProduction($keys);
        $this->signInAdmin();
        $page = $this->get('/admin')->assertOk()->assertSee('data-payments-blocked', false)->assertSee('Payments are blocked')->assertSee('data-unfunded-sales="1"', false)->assertSee('$30.00')->assertDontSee('fake_not_a_real');
        foreach ($says as $text) {
            $page->assertSee($text);
        }
    }

    public function test_admin_home_has_no_warning_when_all_is_well_or_simulated_on_a_computer(): void
    {
        $this->signInAdmin();
        $this->onProduction(self::FULL);
        $this->get('/admin')->assertOk()->assertDontSee('data-payments-blocked', false)->assertDontSee('data-unfunded-sales', false);
        config(['app.env' => 'local']);
        $this->stripeSettings(self::NONE);
        $this->get('/admin')->assertOk()->assertDontSee('data-payments-blocked', false);
    }

    // Set-up

    private function signInAdmin(): void
    {
        $this->signIn(Role::PlatformAdmin);
    }

    private function sandboxOnProduction(array $keys): void
    {
        $this->setUpSandboxes();
        $this->onProduction($keys);
        $this->startSandbox();
        $this->switchRole('employer');
    }

    /** Bought while nothing was real (as the demo seed's were): no Stripe money behind them. */
    private function simulatedCredits(int $cents): void
    {
        $this->travel(1)->minutes();
        app(SolvencyGuard::class)->paused(fn () => app(CreditLedger::class)->purchase($this->acme, $cents, 'SIM-'.(CreditPurchase::max('id') + 1)));
    }

    /** @return list<Redemption> cleared while payments were blocked, with no Stripe money to pay them from */
    private function waitingSales(array $amounts): array
    {
        $this->simulatedCredits(array_sum($amounts));
        $this->blockPayments();
        $this->give(array_sum($amounts));
        $sales = array_map(function ($cents) {
            $this->travel(1)->minutes();

            return $this->spend($cents);
        }, $amounts);
        $this->assertSame(array_fill(0, count($amounts), 'unfunded'), $this->statuses($sales));

        return $sales;
    }

    private function paidEvent(int $cents): array
    {
        $this->travel(1)->minutes();

        return $this->stripeEvent('payment_intent.succeeded', $this->unpaid($cents)[1]);
    }

    /** @param  list<Redemption>  $sales */
    private function statuses(array $sales): array
    {
        return array_map(fn (Redemption $r) => MerchantPayout::where('redemption_id', $r->id)->sole()->status, $sales);
    }
}
