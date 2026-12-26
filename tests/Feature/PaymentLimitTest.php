<?php

namespace Tests\Feature;

use App\Enums\DenialReason;
use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\AutomaticPaymentLimit;
use App\Services\CreditLedger;
use App\Services\PayCodes;
use App\Services\Payments\MerchantPayouts;
use App\Services\Payments\TransferGate;
use App\Services\RedemptionReviewService;
use App\Services\RedemptionService;
use App\Services\Solvency\SolvencyCheck;
use App\Support\PaymentLimits;
use App\Support\TaxBreakdown;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\PlacesMerchantsInTheDistrict;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\SetsPaymentLimits;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * The automatic payment limit (ADR 0053): over $50 for one payment, or over
 * $75 for one employee in any 24 hours, waits for a person however safe the
 * AI says it is. Stripe and the AI are faked; the AI clears unless a test
 * says otherwise. The two-at-once cases: MysqlPaymentLimitRaceTest and
 * SqlitePaymentLimitRaceTest.
 */
class PaymentLimitTest extends TestCase
{
    use MakesCorrections, PlacesMerchantsInTheDistrict, RefreshDatabase, SeedsOnAFixedDate, SetsPaymentLimits, UsesFakeStripe;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->fakeStripe();
        $this->onboard();
        $this->stripePurchase(200000);
        $this->employee = $this->shopper();
        app(CreditLedger::class)->allocate(Employer::orderBy('id')->firstOrFail(), $this->employee, 60000);
        $this->aiSays('clear');
    }

    private function aiSays(string $decision, int $score = 5): FakeClaudeClient
    {
        $this->app->instance(ClaudeClient::class, $ai = FakeClaudeClient::verdict($score, $decision));

        return $ai;
    }

    private function pay(int $cents, ?Merchant $at = null, ?TaxBreakdown $tax = null, ?Employee $who = null): Redemption
    {
        return app(RedemptionService::class)->redeem(($who ?? $this->employee)->fresh(), $at ?? $this->farragut(), $cents, tax: $tax);
    }

    private function payInPerson(int $cents, ?Merchant $at = null): Redemption
    {
        $codes = app(PayCodes::class);
        $merchant = $at ?? $this->farragut();

        return $codes->confirm($codes->lookup($merchant, $codes->issue($this->employee->fresh(), $merchant, $cents)->code), $merchant);
    }

    private function anotherShop(): Merchant
    {
        return Merchant::where('name', 'Press Room Deli')->firstOrFail();
    }

    private function assertCleared(Redemption $r): void
    {
        $this->assertSame([Redemption::STATUS_APPROVED, null], [$r->fresh()->status, $r->fresh()->limit_reason]);
        $this->assertTrue(app(TransferGate::class)->allows($r));
    }

    /** Waiting for a person: the merchant has earned nothing, nothing went to Stripe, and the AI's own answer is kept. */
    private function assertWaits(Redemption $r, string $reason): void
    {
        $r = $r->fresh();
        $this->assertSame([Redemption::STATUS_UNDER_REVIEW, $reason, 'clear'], [$r->status, $r->limit_reason, $r->ai_decision]);
        $this->assertFalse(app(TransferGate::class)->allows($r));
        $this->assertSame(0, MerchantPayout::where('redemption_id', $r->id)->count());
        $this->assertSame(0, CreditLedgerEntry::where('redemption_id', $r->id)->where('type', CreditLedgerEntry::TYPE_MERCHANT_EARNED)->count());
        $this->assertSame(0, $this->transfersFor($r));
    }

    private function transfersFor(Redemption $r): int
    {
        return count(array_filter($this->stripe->callsOf('transfer'), fn ($t) => $t['metadata']['lg_redemption_id'] === (string) $r->id));
    }

    public function test_exactly_50_dollars_clears_and_one_cent_more_waits(): void
    {
        $this->assertCleared($at = $this->pay(5000));
        $this->assertSame([5000, 7500, 5000, 1], [$at->limit_payment_cents, $at->limit_daily_cents, $at->limit_daily_total_cents, $this->transfersFor($at)]);

        $this->travel(2)->days();
        $this->assertWaits($over = $this->pay(5001), PaymentLimits::OVER_PAYMENT);
        $this->assertSame([5000, 7500, 5001], [$over->limit_payment_cents, $over->limit_daily_cents, $over->limit_daily_total_cents]);
    }

    public function test_the_limit_counts_the_tax(): void
    {
        $with = fn (int $subtotal, int $tax) => new TaxBreakdown(TaxBreakdown::ADDED, $subtotal + $tax, $subtotal, $tax);

        $this->assertCleared($this->pay(5000, tax: $with(4545, 455)));
        $this->travel(2)->days();
        // $45.46 before tax, $50.01 with it.
        $this->assertWaits($this->pay(5001, tax: $with(4546, 455)), PaymentLimits::OVER_PAYMENT);
    }

    public function test_exactly_75_dollars_in_24_hours_clears_and_one_cent_more_waits(): void
    {
        $this->assertCleared($this->pay(4500));
        $this->assertCleared($at = $this->pay(3000));
        $this->assertSame(7500, $at->limit_daily_total_cents);

        $this->travel(2)->days();
        $this->assertCleared($this->pay(4500));
        $this->assertWaits($over = $this->pay(3001), PaymentLimits::OVER_DAILY);
        $this->assertSame(7501, $over->limit_daily_total_cents);
        // What waits uses no room: $30 more still fits exactly.
        $this->assertCleared($this->pay(3000));
        $this->assertWaits($this->pay(1), PaymentLimits::OVER_DAILY);
    }

    public function test_any_24_hours_not_a_calendar_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-26 23:00:00', 'America/New_York'));
        $this->assertCleared($this->pay(4500));

        Carbon::setTestNow(Carbon::parse('2026-10-27 22:59:59', 'America/New_York'));
        $this->assertWaits($this->pay(4500), PaymentLimits::OVER_DAILY);

        Carbon::setTestNow(Carbon::parse('2026-10-27 23:00:00', 'America/New_York'));
        $this->assertCleared($this->pay(4500));
    }

    /** Finn's condition: no way round the total with a second shop, or by mixing the two ways of paying. */
    public function test_two_shops_or_both_ways_of_paying_share_one_24_hour_total(): void
    {
        $ways = [
            'two shops, to go' => [fn () => $this->pay(4500), fn () => $this->pay(4500, $this->anotherShop())],
            'to go, then in person' => [fn () => $this->pay(4500), fn () => $this->payInPerson(4500)],
            'in person, then to go' => [fn () => $this->payInPerson(4500), fn () => $this->pay(4500)],
            'in person at two shops' => [fn () => $this->payInPerson(4500), fn () => $this->payInPerson(4500, $this->anotherShop())],
            'both at once' => [fn () => $this->pay(4500), fn () => $this->payInPerson(4500, $this->anotherShop())],
        ];

        foreach ($ways as $name => [$first, $second]) {
            $this->travel(2)->days();
            $this->assertTrue($first()->isApproved(), $name);
            $this->assertWaits($second(), PaymentLimits::OVER_DAILY);
        }
    }

    public function test_each_employee_has_their_own_total(): void
    {
        $other = Employee::orderBy('id')->skip(2)->firstOrFail();
        app(CreditLedger::class)->allocate(Employer::orderBy('id')->firstOrFail(), $other, 5000);

        $this->assertCleared($this->pay(4500));
        $this->assertCleared($this->pay(4500, who: $other));
    }

    public function test_a_payment_a_person_approved_uses_no_room_and_a_refund_frees_none(): void
    {
        $waiting = $this->pay(6000);
        app(RedemptionReviewService::class)->approve($waiting, $this->signIn(Role::BidAdmin), 'Receipt checked with the shop.');
        $this->assertCleared($paid = $this->pay(4500));

        // Refunded in full at the ledger: it still cleared without a person.
        CreditLedgerEntry::create(['employee_id' => $this->employee->id, 'amount_cents' => 4500, 'type' => CreditLedgerEntry::TYPE_REFUND,
            'redemption_id' => $paid->id, 'description' => 'Example refund', 'created_at' => now()]);
        $this->assertSame(9000, app(AutomaticPaymentLimit::class)->check($this->employee->id, 4500)['limit_daily_total_cents']);
    }

    /** Finn's condition: the credits of a waiting payment stay set aside, so they can't be spent elsewhere. */
    public function test_credits_in_a_waiting_payment_cannot_be_spent_elsewhere_meanwhile(): void
    {
        $balance = $this->employee->fresh()->balanceCents();
        $most = $balance - 400;
        $this->setPaymentLimits(0, 0);

        $waiting = $this->pay($most);
        $this->assertWaits($waiting, PaymentLimits::OVER_PAYMENT);
        $this->assertSame(400, $this->employee->fresh()->balanceCents());

        foreach ([fn () => $this->pay(401, $this->anotherShop()), fn () => $this->payInPerson(401, $this->anotherShop())] as $spend) {
            try {
                $spend();
                $this->fail('Credits already set aside were spent again.');
            } catch (ValidationException $e) {
                $this->assertSame(['That is more than the available balance.'], $e->validator->errors()->all());
            }
        }
        $this->assertSame([400, 1], [$this->employee->fresh()->balanceCents(), Redemption::where('employee_id', $this->employee->id)->whereNotNull('limit_payment_cents')->count()]);

        // Only a person's No gives them back, once.
        app(RedemptionReviewService::class)->deny($waiting, $this->signIn(Role::BidAdmin), 'No purchase happened.', DenialReason::NoPurchase);
        $this->assertSame($balance, $this->employee->fresh()->balanceCents());
        $this->assertFalse(app(TransferGate::class)->allows($waiting));
        $this->assertTrue(app(SolvencyCheck::class)->now()->passes());
    }

    public function test_once_a_person_approves_it_is_paid_exactly_once(): void
    {
        $waiting = $this->pay(6000);
        $this->assertWaits($waiting, PaymentLimits::OVER_PAYMENT);

        // Retries and new Stripe money don't let it out.
        app(MerchantPayouts::class)->send($this->farragut());
        app(MerchantPayouts::class)->sendWaitingFor($this->employee->employer_id);
        $this->assertSame(0, $this->transfersFor($waiting));

        app(RedemptionReviewService::class)->approve($waiting, $this->signIn(Role::BidAdmin), 'Receipt checked with the shop.');
        app(MerchantPayouts::class)->send($this->farragut());

        $this->assertTrue(app(TransferGate::class)->allows($waiting));
        $this->assertSame(1, $this->transfersFor($waiting));
        $this->assertTrue(app(SolvencyCheck::class)->now()->passes());
    }

    public static function aiHolds(): array
    {
        return ['the AI says hold' => [fn () => FakeClaudeClient::verdict(82, 'hold')], 'clear, but a high score' => [fn () => FakeClaudeClient::verdict(70, 'clear')],
            'the AI fails' => [fn () => new FakeClaudeClient(new RuntimeException('timeout'))]];
    }

    /** It only makes things stricter. */
    #[DataProvider('aiHolds')]
    public function test_it_never_clears_what_the_ai_held(\Closure $ai): void
    {
        $this->highPaymentLimits();
        $this->app->instance(ClaudeClient::class, $ai());

        $small = $this->pay(500);
        $this->assertSame([Redemption::STATUS_UNDER_REVIEW, 'hold', null], [$small->status, $small->ai_decision, $small->limit_reason]);

        // Over the limit too: both are recorded.
        $this->setPaymentLimits(5000, 7500);
        $both = $this->pay(6000);
        $this->assertSame([Redemption::STATUS_UNDER_REVIEW, 'hold', PaymentLimits::OVER_PAYMENT], [$both->status, $both->ai_decision, $both->limit_reason]);
    }

    public static function brokenLimits(): array
    {
        return ['none at all' => [null], 'too large' => [[50001, 50001]], 'total too large' => [[5000, 50001]], 'total below one payment' => [[5000, 4999]]];
    }

    #[DataProvider('brokenLimits')]
    public function test_a_missing_or_invalid_limit_holds_every_payment(?array $limits): void
    {
        DB::table('payment_limit_changes')->delete();
        $limits === null ?: $this->setPaymentLimits(...$limits);

        $this->assertNull(PaymentLimits::current());
        $this->assertWaits($this->pay(100), PaymentLimits::NOT_SET);
        $this->assertWaits($this->payInPerson(100), PaymentLimits::NOT_SET);
    }

    public function test_which_limits_are_valid(): void
    {
        foreach ([[0, 0], [0, 7500], [5000, 5000], [50000, 50000]] as $good) {
            $this->assertTrue((new PaymentLimits(...$good))->isValid(), implode('/', $good));
        }
        foreach ([[-1, 7500], [-5, -5], [5000, -1], [5001, 5000], [5000, 50001]] as $bad) {
            $this->assertFalse((new PaymentLimits(...$bad))->isValid(), implode('/', $bad));
            $this->assertSame(PaymentLimits::NOT_SET, (new PaymentLimits(...$bad))->reasonToWait(1, 1));
        }
    }

    public function test_zero_makes_every_payment_wait(): void
    {
        $this->setPaymentLimits(0, 0);

        $this->assertWaits($this->pay(1), PaymentLimits::OVER_PAYMENT);
    }

    /** Defence in depth: a payment marked approved some other way, with no person's decision, is still refused. */
    public function test_the_transfer_gate_refuses_an_over_limit_payment_nobody_approved(): void
    {
        $paid = $this->pay(4500);
        $this->assertTrue(app(TransferGate::class)->allows($paid));

        foreach ([['limit_reason' => PaymentLimits::OVER_DAILY], ['amount_cents' => 5001], ['limit_daily_total_cents' => 7501]] as $change) {
            $was = array_intersect_key($paid->fresh()->getAttributes(), $change);
            DB::table('redemptions')->where('id', $paid->id)->update($change);
            $this->assertFalse(app(TransferGate::class)->allows($paid), json_encode($change));
            DB::table('redemptions')->where('id', $paid->id)->update($was);
        }
        $this->assertTrue(app(TransferGate::class)->allows($paid));
    }

    public function test_a_payment_cleared_before_there_were_limits_can_still_be_sent(): void
    {
        $this->highPaymentLimits();
        $old = $this->pay(9000);
        DB::table('redemptions')->where('id', $old->id)->update(['limit_payment_cents' => null, 'limit_daily_cents' => null, 'limit_daily_total_cents' => null]);
        $this->setPaymentLimits(5000, 7500);

        $this->assertTrue(app(TransferGate::class)->allows($old));
    }

    public function test_a_change_applies_to_new_payments_only(): void
    {
        $waiting = $this->pay(6000);
        $this->highPaymentLimits();
        $this->assertWaits($waiting, PaymentLimits::OVER_PAYMENT);
        $cleared = $this->pay(6000);
        $this->setPaymentLimits(0, 0);
        $this->assertCleared($cleared);
    }

    public function test_only_the_redemption_service_records_a_payment(): void
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (preg_match('/Redemption::(create|insert|forceCreate|upsert|firstOrCreate|updateOrCreate)\(|new Redemption\b(?!\w)|table\(\'redemptions\'\)->(insert|upsert)/', (string) file_get_contents((string) $file))) {
                $found[] = basename((string) $file);
            }
        }

        $this->assertSame(['RedemptionService.php'], $found, 'A new way to record a payment must go through the automatic limit.');
    }
}
