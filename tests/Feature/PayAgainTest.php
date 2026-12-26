<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\MerchantPayout;
use App\Models\PayoutRepayment;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Payments\MerchantPayouts;
use App\Services\Payments\PayAgain;
use App\Services\Payments\StripeReconciliation;
use App\Services\Solvency\SolvencyCheck;
use App\Services\Solvency\SolvencyRefused;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\BlocksPayments;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\MakesStripeChanges;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SetsPaymentLimits;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * "Pay again" (ADR 0051): a platform admin pays a merchant what was reversed
 * in the Stripe Dashboard. Whatever goes wrong, the money stays owed, nothing
 * is lost and nothing is paid twice.
 */
class PayAgainTest extends TestCase
{
    use BlocksPayments;
    use MakesCorrections;
    use MakesDashboardRefunds;
    use MakesStripeChanges;
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use SetsPaymentLimits;
    use UsesFakeStripe;

    private User $by;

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
        $this->by = $this->admin();
    }

    // Paying again

    public function test_the_whole_payout_reversed_then_paid_again(): void
    {
        $payout = $this->reversed(10000, 10000);
        $purchase = $payout->creditPurchase;
        $this->assertOwed(10000);

        $again = $this->payAgain($payout, 10000);

        $this->assertSame([MerchantPayout::STATUS_SENT, 10000, null, null], [$again->payout->status, $again->payout->amount_cents, $again->payout->redemption_id, $again->payout->credit_purchase_id]);
        $this->assertNotNull($again->sent_at);
        $this->assertSame([10000, 10000], array_column($this->stripe->transfers, 'amount'));
        $this->assertSame(['merchant payout -100.00', 'merchant payout_reversed +100.00', 'merchant payout -100.00'], array_slice($this->allLines(), -3));
        $this->assertSame(0, $purchase->fresh()->unclaimedCents(), 'The purchase isn\'t claimed twice');
        $this->assertStringContainsString('$100.00 paid again '.$again->payout->stripe_transfer_id, implode(' ', $payout->sale()->auditTrail()));
        $this->assertOwed(0);
        $this->assertEverythingMatches();
    }

    public function test_part_reversed_then_another_part_each_paid_again_for_exactly_that(): void
    {
        $payout = $this->reversed(10000, 3000);
        $this->payAgain($payout, 3000);
        $this->assertRefused(fn () => $this->payAgain($payout, 3000), 'Nothing is owed again');

        $this->reverseMore($payout, 2500);
        $this->assertOwed(2500);
        $this->payAgain($payout, 2500);

        $this->assertSame([10000, 3000, 2500], array_column($this->stripe->transfers, 'amount'));
        $this->assertSame(2, $payout->paidAgain()->count());
        $this->assertOwed(0);
        $this->assertEverythingMatches();
    }

    public function test_the_new_transfer_has_its_own_key_so_the_reversed_one_is_never_taken_for_it(): void
    {
        $payout = $this->reversed(5000, 5000);
        $again = $this->payAgain($payout, 5000)->payout;
        $this->assertNotSame($payout->idempotency_key, $again->idempotency_key);
        $this->assertNotSame($payout->stripe_transfer_id, $again->stripe_transfer_id);
        $this->assertStringContainsString('-p'.$again->id.'-', $again->idempotency_key);
        $this->assertArrayNotHasKey('source_transaction', $this->stripe->transfers[1]);
    }

    // Never twice

    public function test_a_double_click_an_old_form_and_retry_never_pay_twice(): void
    {
        $payout = $this->reversed(5000, 5000);
        $key = (string) Str::uuid();
        $first = $this->payAgain($payout, 5000, $key);
        $this->assertTrue($first->is($this->payAgain($payout, 5000, $key)), 'The same form: the same decision');
        $this->assertRefused(fn () => $this->payAgain($payout, 5000), 'Nothing is owed again');
        app(MerchantPayouts::class)->send($this->farragut());
        app(MerchantPayouts::class)->sendRepayment($first);

        $this->assertCount(2, $this->stripe->transfers);
        $this->assertSame(1, PayoutRepayment::count());
        $this->assertEverythingMatches();
    }

    public function test_a_lost_answer_is_found_at_stripe_and_never_sent_again(): void
    {
        $payout = $this->reversed(5000, 5000);
        $this->loseNextTransferAnswer();
        $again = $this->payAgain($payout, 5000);
        $this->assertSame([MerchantPayout::STATUS_PENDING, null], [$again->payout->status, $again->sent_at]);
        $this->assertOwed(5000);
        $this->assertRefused(fn () => $this->payAgain($payout, 5000), 'already being paid again');

        app(MerchantPayouts::class)->send($this->farragut());

        $this->assertCount(2, $this->stripe->transfers);
        $this->assertSame([MerchantPayout::STATUS_SENT, true], [$again->payout->fresh()->status, $again->fresh()->sent_at !== null]);
        $this->assertEverythingMatches();
    }

    public function test_the_webhook_records_it_when_the_answer_was_lost(): void
    {
        $payout = $this->reversed(5000, 5000);
        $this->loseNextTransferAnswer();
        $again = $this->payAgain($payout, 5000);

        $event = $this->stripeEvent('transfer.created', end($this->stripe->transfers));
        $this->postWebhook($event)->assertOk();
        $this->postWebhook(['id' => 'evt_test_twice'] + $event)->assertOk();

        $this->assertNotNull($again->fresh()->sent_at);
        $this->assertOwed(0);
        $this->assertEverythingMatches();
    }

    /** During a rollback, older code records a found transfer but doesn't know about the decision. */
    public function test_one_that_older_code_recorded_as_sent_doesnt_block_the_next(): void
    {
        $payout = $this->reversed(10000, 3000);
        $first = $this->payAgain($payout, 3000);
        DB::table('payout_repayments')->update(['sent_at' => null]);
        $this->reverseMore($payout, 2000);
        $this->payAgain($payout, 2000);
        $this->assertNotNull($first->fresh()->sent_at);
        $this->assertSame([10000, 3000, 2000], array_column($this->stripe->transfers, 'amount'));
        $this->assertOwed(0);
        $this->assertEverythingMatches();
    }

    public function test_the_database_itself_refuses_a_second_open_one(): void
    {
        $payout = $this->reversed(5000, 5000);
        $this->stripe->transferFailures = [['Refused.']];
        $open = $this->payAgain($payout, 5000);
        $this->assertTrue($open->isOpen());
        $row = fn () => ['reversed_payout_id' => $payout->id, 'payout_id' => MerchantPayout::orderBy('id')->value('id'), 'reason' => 'Example', 'request_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()];

        try {
            DB::transaction(fn () => DB::table('payout_repayments')->insert($row()));
            $this->fail('A second open one was saved.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('open_payout_id', $e->getMessage());
        }
        app(MerchantPayouts::class)->send($this->farragut());
        $this->assertFalse($open->fresh()->isOpen());
        DB::table('payout_repayments')->insert($row());
        $this->assertSame(2, PayoutRepayment::count(), 'Once it is sent, another may open');
    }

    // The four cases, and more: it stays owed

    public function test_stripes_balance_is_too_low_so_it_stays_owed_and_the_same_one_is_retried(): void
    {
        $payout = $this->reversed(5000, 5000);
        $this->stripe->transferFailures = [['Stripe says the platform balance is too low for this transfer yet.'], ['Stripe says the platform balance is too low for this transfer yet.']];
        $again = $this->payAgain($payout, 5000);
        app(MerchantPayouts::class)->send($this->farragut());

        $this->assertSame([MerchantPayout::STATUS_FAILED, null], [$again->payout->fresh()->status, $again->fresh()->sent_at]);
        $this->assertStringContainsString('balance is too low', $again->payout->fresh()->failure_reason);
        $this->assertOwed(5000);
        $this->assertRefused(fn () => $this->payAgain($payout, 5000), 'already being paid again');
        $this->assertTrue(app(SolvencyCheck::class)->now()->passes());
        $this->assertContains('$50.00 owed to Farragut Grind through Stripe is not sent yet (Stripe says the platform balance is too low for this transfer yet.).', $this->notes());

        app(MerchantPayouts::class)->send($this->farragut());
        $this->assertSame([5000, 5000], array_column($this->stripe->transfers, 'amount'));
        $this->assertSame(1, PayoutRepayment::count());
        $this->assertOwed(0);
        $this->assertEverythingMatches();
    }

    public function test_the_merchants_stripe_account_is_restricted_before_the_decision(): void
    {
        $payout = $this->reversed(5000, 5000);
        $this->restrict(true);
        $before = $this->moneyRows();
        $this->assertRefused(fn () => $this->payAgain($payout, 5000), 'can\'t receive money right now');
        $this->assertSame([$before, 0, 1], [$this->moneyRows(), PayoutRepayment::count(), count($this->stripe->transfers)]);
        $this->assertOwed(5000);

        $this->restrict(false);
        $this->payAgain($payout, 5000);
        $this->assertOwed(0);
        $this->assertEverythingMatches();
    }

    public function test_the_merchants_stripe_account_is_closed_but_we_were_not_told_yet(): void
    {
        $payout = $this->reversed(5000, 5000);
        $this->stripe->transferFailures = [['Stripe says this account can\'t receive transfers.']];
        $again = $this->payAgain($payout, 5000);
        $this->assertSame(MerchantPayout::STATUS_FAILED, $again->payout->status);
        $this->restrict(true);
        app(MerchantPayouts::class)->send($this->farragut());
        $this->assertOwed(5000);
        $this->assertCount(1, $this->stripe->transfers);

        // A new account, later: the same payment goes there, once.
        $this->farragut()->forceFill(['stripe_account_id' => 'acct_test_new'])->save();
        $this->restrict(false);
        app(MerchantPayouts::class)->send($this->farragut());
        $this->assertSame([2, 'acct_test_new'], [count($this->stripe->transfers), $this->stripe->transfers[1]['destination']]);
        $this->assertOwed(0);
    }

    public function test_the_merchant_was_removed_before_or_after_the_decision(): void
    {
        $payout = $this->reversed(5000, 5000);
        $live = $this->farragut()->live_at;
        DB::table('merchants')->where('id', $payout->merchant_id)->update(['live_at' => null]);
        $this->assertRefused(fn () => $this->payAgain($payout->fresh(), 5000), 'no longer an approved, live merchant');
        $this->assertOwed(5000);

        DB::table('merchants')->where('id', $payout->merchant_id)->update(['live_at' => $live]);
        $this->stripe->transferFailures = [['Refused.']];
        $again = $this->payAgain($payout->fresh(), 5000);
        DB::table('merchants')->where('id', $payout->merchant_id)->update(['live_at' => null]);
        app(MerchantPayouts::class)->send($this->farragut());
        $this->assertSame([MerchantPayout::STATUS_FAILED, PayAgain::NOT_LIVE, 1], [$again->payout->fresh()->status, $again->payout->fresh()->failure_reason, count($this->stripe->transfers)]);
        $this->assertOwed(5000);

        // The merchant and both payouts can't be deleted: the database keeps who is owed what.
        foreach ([['merchants', $payout->merchant_id], ['merchant_payouts', $payout->id], ['merchant_payouts', $again->payout_id]] as [$table, $id]) {
            try {
                DB::transaction(fn () => DB::table($table)->where('id', $id)->delete());
                $this->fail("{$table} #{$id} was deleted.");
            } catch (QueryException) {
                $this->assertTrue(DB::table($table)->where('id', $id)->exists());
            }
        }

        DB::table('merchants')->where('id', $payout->merchant_id)->update(['live_at' => $live]);
        app(MerchantPayouts::class)->send($this->farragut());
        $this->assertOwed(0);
        $this->assertCount(2, $this->stripe->transfers);
    }

    public function test_the_second_payment_is_itself_reversed_and_paid_again(): void
    {
        $payout = $this->reversed(10000, 10000);
        $second = $this->payAgain($payout, 10000)->payout;
        $this->reverseMore($second, 4000);

        $this->assertOwed(4000);
        $this->assertRefused(fn () => $this->payAgain($payout, 10000), 'Nothing is owed again');
        $this->assertRefused(fn () => $this->payAgain($second->fresh(), 10000), 'has changed since you reviewed it (now $40.00)');
        $third = $this->payAgain($second->fresh(), 4000)->payout;

        $this->assertTrue($payout->sale()->is($third->sale()), 'Still the same sale, for the fraud gate');
        $this->assertSame([10000, 10000, 4000], array_column($this->stripe->transfers, 'amount'));
        $this->assertSame(10000, 24000 - (int) CreditLedgerEntry::where('type', CreditLedgerEntry::TYPE_PAYOUT_REVERSED)->sum('amount_cents'), 'The shop has the $100.00 once');
        $this->assertOwed(0);
        $this->assertEverythingMatches();
    }

    // Who, why, and the checks before money leaves

    #[DataProvider('others')]
    public function test_only_a_platform_admin_with_a_reason(Role $role): void
    {
        $payout = $this->reversed(5000, 5000);
        $this->assertRefused(fn () => app(PayAgain::class)->pay($payout, 5000, 'Example reason.', User::factory()->role($role)->create(), (string) Str::uuid()), 'Only a platform admin', LogicException::class);
        $this->assertRefused(fn () => app(PayAgain::class)->pay($payout, 5000, '  ok ', $this->by, (string) Str::uuid()), '5 to 500 characters');
        $this->assertSame(0, PayoutRepayment::count());
    }

    public static function others(): array
    {
        return collect(Role::cases())->reject(fn (Role $r) => $r === Role::PlatformAdmin)->mapWithKeys(fn (Role $r) => [$r->value => [$r]])->all();
    }

    public function test_an_amount_that_changed_since_the_page_was_opened_is_refused(): void
    {
        $payout = $this->reversed(10000, 3000);
        $this->reverseMore($payout, 1000);
        $this->assertRefused(fn () => $this->payAgain($payout, 3000), 'now $40.00');
        $this->assertCount(1, $this->stripe->transfers);
    }

    public function test_the_fraud_gate_is_asked_when_deciding_and_again_when_sending(): void
    {
        $payout = $this->reversed(5000, 5000);
        $sale = $payout->sale();
        Redemption::whereKey($sale->id)->update(['ai_decision' => 'hold']);
        $this->assertRefused(fn () => $this->payAgain($payout, 5000), 'fraud gate');

        Redemption::whereKey($sale->id)->update(['ai_decision' => 'clear']);
        $this->stripe->transferFailures = [['Refused.']];
        $again = $this->payAgain($payout, 5000);
        Redemption::whereKey($sale->id)->update(['ai_decision' => 'hold']);
        app(MerchantPayouts::class)->send($this->farragut());
        $this->assertStringContainsString('gate', $again->payout->fresh()->failure_reason);
        $this->assertCount(1, $this->stripe->transfers);
        $this->assertOwed(5000);
    }

    public function test_the_solvency_check_is_asked_before_it_is_sent(): void
    {
        $payout = $this->reversed(5000, 5000);
        CreditLedgerEntry::create(['merchant_id' => $payout->merchant_id, 'amount_cents' => 100, 'type' => CreditLedgerEntry::TYPE_MERCHANT_EARNED, 'description' => 'Synthetic test line', 'created_at' => now()]);
        $again = $this->payAgain($payout, 5000);
        $this->assertSame([MerchantPayout::STATUS_OWED, 1], [$again->payout->status, count($this->stripe->transfers)]);
        $this->assertStringContainsString('less money than it has promised', $again->payout->failure_reason);
        $this->assertOwed(5000);
    }

    public function test_it_is_refused_while_payments_are_blocked_and_never_simulated(): void
    {
        $payout = $this->reversed(5000, 5000);
        $this->blockPayments();
        $this->assertRefused(fn () => $this->payAgain($payout, 5000), 'aren\'t available right now');
        $this->assertSame([0, 5000], [PayoutRepayment::count(), PayAgain::owedCents($payout)]);
    }

    public function test_a_payout_that_was_not_reversed_cant_be_paid_again(): void
    {
        $this->buy(5000);
        $this->give(5000);
        $this->assertRefused(fn () => $this->payAgain($this->spend(5000)->stripePayout, 5000), 'Nothing is owed again');
    }

    public function test_the_decision_never_changes_and_outlives_the_admin(): void
    {
        $again = $this->payAgain($this->reversed(5000, 5000), 5000);
        $this->assertRefused(fn () => $again->update(['reason' => 'Other']), 'append-only', LogicException::class);
        $this->assertRefused(fn () => $again->delete(), 'append-only', LogicException::class);
        $this->by->delete();
        $this->assertSame([null, 'Example reason (synthetic).'], [$again->fresh()->decided_by_user_id, $again->fresh()->reason]);
    }

    public function test_the_merchant_and_the_bid_see_it_once(): void
    {
        $payout = $this->reversed(5000, 5000);
        $again = $this->payAgain($payout, 5000);
        $this->assertNotContains(true, array_map(fn ($n) => str_contains($n, 'Farragut Grind'), $this->notes()));
        $this->signIn(Role::Merchant);
        $this->get('/merchant')->assertOk()->assertSee('Paid again after a reversal in Stripe')->assertSee($again->payout->stripe_transfer_id)->assertDontSee('A person decides what happens next');
        $this->signIn(Role::BidAdmin);
        $this->get('/bid-admin/participation')->assertOk()->assertSee('data-label="Owed via Stripe test mode" class="px-5 py-3 text-right">$0.00', false);
    }

    /**
     * Fifteen random orders of reversing, paying again, failures, lost answers
     * and retries: after every step the shop has been paid, or is owed,
     * exactly the sale.
     */
    public function test_random_sequences_never_pay_more_than_was_reversed(): void
    {
        $this->buy(15 * 5000);
        $this->give(15 * 5000);
        $known = MerchantPayout::max('id');
        foreach (range(1, 15) as $seed) {
            // Its own generator: Faker reseeds mt_rand() when its old objects are freed.
            $random = new Randomizer(new Mt19937($seed));
            $this->travel(25)->hours(); // each sale on its own day, inside the 24-hour limit
            $sale = $this->spend(5000);
            foreach (range(1, 8) as $step) {
                $rows = MerchantPayout::where('id', '>', $known)->orderBy('id')->get()->filter(fn ($p) => $p->sale()->is($sale))->values();
                $one = $rows[$random->getInt(0, $rows->count() - 1)];
                $with = in_array($one->status, ['sent', 'reversed'], true) ? $one->amount_cents - $one->reversedCents() : 0;
                try {
                    match ($random->getInt(0, 4)) {
                        0, 1 => $with > 0 ? $this->reverseMore($one, $random->getInt(1, $with)) : null,
                        2 => $this->payAgain($one, PayAgain::owedCents($one)),
                        3 => [$this->stripe->transferFailures = [['Refused.']], $this->payAgain($one, PayAgain::owedCents($one))],
                        4 => app(MerchantPayouts::class)->send($this->farragut()),
                    };
                } catch (\InvalidArgumentException|SolvencyRefused) {
                    // Refused: the checks below still hold.
                }
                $this->stripe->transferFailures = [];
                $has = collect($this->stripe->transfers)->filter(fn ($t) => $t['metadata']['lg_redemption_id'] === (string) $sale->id)
                    ->sum(fn ($t) => $this->stripe->transfer($t['id'])['amount'] - ($this->stripe->transfer($t['id'])['amount_reversed'] ?? 0));
                $this->assertLessThanOrEqual(5000, $has, "seed {$seed} step {$step}");
                $this->assertSame(5000 - $has, $this->farragut()->owedViaStripeCents(), "seed {$seed} step {$step}: paid plus owed is the sale");
            }
            // Finish it, so the next sale starts with nothing owed.
            app(MerchantPayouts::class)->send($this->farragut());
            MerchantPayout::where('id', '>', $known)->orderBy('id')->get()->each(fn ($p) => PayAgain::owedCents($p) > 0 ? $this->payAgain($p, PayAgain::owedCents($p)) : null);
            $this->assertOwed(0);
        }
        $this->assertEverythingMatches();
    }

    // Set-up

    public function test_the_same_form_again_never_reaches_stripe_and_with_anything_changed_is_refused(): void
    {
        $payout = $this->reversed(5000, 5000);
        $key = (string) Str::uuid();
        $this->stripe->transferFailures = [['Example: Stripe refused it.', true]];
        $first = $this->payAgain($payout, 5000, $key);
        $this->assertSame(MerchantPayout::STATUS_FAILED, $first->payout->status);
        $calls = $this->stripe->calls;

        // Still owed, but sending it again is Retry owed transfers' job: this form was already dealt with.
        $this->assertTrue($first->is($this->payAgain($payout, 5000, $key)));
        $changed = 'already sent with other details';
        $this->assertRefused(fn () => $this->payAgain($payout, 4000, $key), $changed);
        $this->assertRefused(fn () => app(PayAgain::class)->pay($payout, 5000, 'Another example reason.', $this->by, $key), $changed);
        $other = User::factory()->role(Role::PlatformAdmin)->create();
        $this->assertRefused(fn () => app(PayAgain::class)->pay($payout, 5000, 'Example reason (synthetic).', $other, $key), $changed);

        $this->assertSame($calls, $this->stripe->calls);
        $this->assertSame([1, 5000], [PayoutRepayment::count(), $first->payout->amount_cents]);
    }

    private function payAgain(MerchantPayout $payout, int $reviewed, ?string $key = null): PayoutRepayment
    {
        return app(PayAgain::class)->pay($payout, $reviewed, 'Example reason (synthetic).', $this->by, $key ?? (string) Str::uuid());
    }

    /** A sale paid through Stripe, then $back of its transfer reversed in the Dashboard. */
    private function reversed(int $cents, int $back): MerchantPayout
    {
        $this->buy($cents);
        $this->give($cents);
        $payout = $this->spend($cents)->stripePayout;
        $this->assertSame(MerchantPayout::STATUS_SENT, $payout->status);
        $this->reverseMore($payout, $back);

        return $payout->fresh();
    }

    private function reverseMore(MerchantPayout $payout, int $cents): void
    {
        $this->travel(1)->minutes();
        $this->stripe->reverseTransfer($payout->stripe_transfer_id, ['amount' => $cents], 'fake-dashboard-'.Str::random(8));
        $this->postWebhook($this->reversedEvent($payout))->assertOk();
        $payout->refresh();
    }

    /** Owed through Stripe, in the ledger and on the merchant's own page. */
    private function assertOwed(int $cents): void
    {
        $this->assertSame($cents, $this->farragut()->owedViaStripeCents());
        $open = MerchantPayout::orderBy('id')->get()->sum(fn ($p) => PayAgain::owedCents($p) + (in_array($p->status, MerchantPayout::UNSENT_STATUSES, true) ? $p->amount_cents : 0));
        $this->assertSame($cents, $open, 'Every cent owed is on exactly one payout');
    }

    private function restrict(bool $restricted): void
    {
        $this->farragut()->forceFill(['stripe_transfers_active' => ! $restricted])->save();
    }

    /** Stripe makes the next transfer, but its answer never reaches us. */
    private function loseNextTransferAnswer(): void
    {
        $this->stripe->loseAnswers = 1;
    }

    /** @return list<string> */
    private function notes(): array
    {
        return app(StripeReconciliation::class)->report()['notes'];
    }
}
