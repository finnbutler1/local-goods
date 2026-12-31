<?php

namespace Tests\Feature;

use App\Enums\DenialReason;
use App\Enums\Role;
use App\Models\Correction;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\Corrections\CorrectionDecisions;
use App\Services\CreditLedger;
use App\Services\Payments\StripeOnboarding;
use App\Services\RedemptionReviewService;
use App\Services\RedemptionService;
use App\Services\Reports\ReturnedCredit;
use App\Support\Money;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Credit a BID admin sent back to the employer by denying a held redemption
 * as suspected abuse (ADR 0016): visible on the employer's Credits page, and
 * still Stripe-funded when it is given out and spent again.
 */
class EmployerReturnedCreditTest extends TestCase
{
    use RefreshDatabase;
    use SeedsOnAFixedDate;
    use UsesFakeStripe;

    private Employer $employer;

    private Merchant $grind;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->employer = Employer::firstOrFail();
        $this->grind = Merchant::where('name', config('demo.accounts.merchant.business'))->firstOrFail();
        $this->admin = User::factory()->role(Role::BidAdmin)->create(['name' => 'Sam Taylor']);
        // Room to hand out the amounts below.
        app(CreditLedger::class)->purchase($this->employer, 100000, 'MPG-TEST-RET');
    }

    private function heldRedemption(string $name, int $cents): Redemption
    {
        $employee = Employee::where('display_name', $name)->firstOrFail();
        app(CreditLedger::class)->allocate($this->employer, $employee, $cents);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(88, 'hold', 'Round amount far above a café ticket.'));

        return app(RedemptionService::class)->redeem($employee->fresh(), $this->grind, $cents);
    }

    private function deny(Redemption $redemption, DenialReason $why): void
    {
        app(RedemptionReviewService::class)->deny($redemption, $this->admin, 'Same round amount every week.', $why);
    }

    public function test_the_credits_page_shows_returned_credit_and_the_totals_add_up(): void
    {
        $first = $this->heldRedemption('Alex Moreau', 30000);
        $second = $this->heldRedemption('Taylor Brennan', 22500);
        $mistake = $this->heldRedemption('Riley Nakamura', 4000);
        $before = $this->employer->balanceCents();

        $this->deny($first, DenialReason::SuspectedAbuse);
        $this->deny($second, DenialReason::SuspectedAbuse);
        $this->deny($mistake, DenialReason::NoPurchase);

        $balance = $this->employer->balanceCents();
        $this->assertSame($before + 52500, $balance, 'Only suspected-abuse denials come back to the employer');
        $this->assertSame(
            (int) CreditPurchase::whereIn('status', CreditPurchase::PAID_STATUSES)->sum('amount_cents')
                - (int) CreditLedgerEntry::where('employer_id', $this->employer->id)->where('type', CreditLedgerEntry::TYPE_ALLOCATION_OUT)->sum('amount_cents') * -1
                + 52500,
            $balance,
            'Ready to give = paid purchases − given out + returned',
        );

        // November 5: October is finished and open, so nothing waits any more.
        $this->travelTo(Carbon::parse('2026-11-05 09:00', 'America/New_York'));
        $this->assertSame($balance, $this->employer->readyCents());
        $this->signIn(Role::EmployerAdmin);
        $page = $this->get('/employer')->assertOk()
            ->assertSee(Money::format($balance))
            ->assertSee('Includes $525.00 returned from 2 payments not approved.')
            ->assertSee('data-returned-credit="52500"', false)
            ->assertSee('Purchases and returned credit')
            ->assertDontSee('+$300.00')
            ->assertDontSee('+$225.00');

        // One total for the month (Finn, 2026-12-30): no day, no single payment, no who or why.
        preg_match_all('/<tr[^>]*data-returned-entry.*?<\/tr>/s', $page->getContent(), $rows);
        $this->assertCount(1, $rows[0], 'The mistake went back to its employee, not here');
        $this->assertSame('+$525.00 2 payments that weren\'t approved · October 2026. Need to know more? Contact Local Goods. Returned credit',
            html_entity_decode(trim(preg_replace('/\s+/', ' ', strip_tags($rows[0][0]))), ENT_QUOTES));
        $page->assertDontSee('suspected abuse');

        foreach (['Alex Moreau', 'Taylor Brennan', 'Sam Taylor'] as $name) {
            $page->assertDontSee($name);
        }
    }

    /** A payment refused today: nothing HR reads, or tries, tells them that or its amount (Finn, 2026-12-30). */
    public function test_it_waits_for_the_next_spending_update(): void
    {
        $held = $this->heldRedemption('Alex Moreau', 31700);
        $this->signIn(Role::EmployerAdmin);
        $pages = ['/employer', '/employer/monthly', '/employer/billing', '/employer/reports?period=2026-10', '/employer/reports?period=2026-Q4', '/employer/people'];
        $read = fn () => array_map(fn (string $page) => preg_replace('/\s+/', ' ', strip_tags($this->get($page)->assertOk()->getContent())), $pages);
        $file = fn () => $this->get('/employer/reports.csv?period=2026-10')->assertOk()->streamedContent();
        [$before, $csv, $ready] = [$read(), $file(), $this->employer->readyCents()];

        $this->deny($held, DenialReason::SuspectedAbuse);

        $this->assertSame($ready + 31700, $this->employer->balanceCents(), 'The ledger gives it back at once');
        $this->assertSame($ready, $this->employer->readyCents());
        $this->assertSame(31700, (new ReturnedCredit($this->employer))->heldBackCents);
        $this->signIn(Role::EmployerAdmin);
        $this->assertSame([$before, $csv], [$read(), $file()], 'Every page and file reads the same as before');

        // Trying to give more than "ready" says the same as before, and gives nothing.
        $someone = $this->employer->employees()->orderBy('id')->skip(5)->firstOrFail();
        $this->post(route('employer.allocations.store'), ['mode' => 'individual', 'tax_cover' => 'employee', 'occasion' => 'recognition', 'amount' => Money::toDollars($ready + 100), 'employee_id' => $someone->id])
            ->assertSessionHasErrors(['amount' => 'That needs '.Money::format($ready + 100).' but only '.Money::format($ready).' of paid credits is available. Buy more credits first.']);
        // And so does a refund: Local Goods can't send back more than HR can see.
        $this->post(route('employer.correction.store'), ['reason' => 'bought_too_much'])->assertSessionHas('status');
        $ask = Correction::where('type', Correction::TYPE_EMPLOYER_REFUND)->latest('id')->firstOrFail();
        $admin = $this->signIn(Role::PlatformAdmin);
        $this->get(route('bid-admin.corrections'))->assertOk()->assertSee('Another $317.00 came back from a payment that wasn\'t approved.');
        try {
            app(CorrectionDecisions::class)->approveEmployerRefund($ask, $admin, 'Checked with the employer.', $ready + 1);
            $this->fail('It refunded credit HR can\'t see');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString(Money::format($ready), $e->getMessage());
        }
    }

    /** It shows with the update that covers it, and one that covers less leaves it out. */
    public function test_it_shows_with_the_first_update_that_covers_it(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 09:00', 'America/New_York'));   // a month with no spending of its own yet
        $people = $this->employer->employees()->orderBy('id')->skip(10)->take(5)->get()->all();
        $spend = function (string $day) use ($people) {
            foreach ($people as $person) {
                $this->travelTo(Carbon::parse("{$day} 12:00", 'America/New_York'));
                app(CreditLedger::class)->allocate($this->employer, $person, 500);
                $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(5, 'clear'));
                app(RedemptionService::class)->redeem($person->fresh(), $this->grind, 450);
            }
        };
        $spend('2026-12-02');
        $this->travelTo(Carbon::parse('2026-12-04 12:00', 'America/New_York'));
        $this->deny($this->heldRedemption('Alex Moreau', 4000), DenialReason::SuspectedAbuse);
        $at = function (string $when): int {
            $this->travelTo(Carbon::parse($when, 'America/New_York'));

            return (new ReturnedCredit($this->employer))->heldBackCents;
        };

        $spend('2026-12-08');
        $this->assertSame(4000, $at('2026-12-09 08:00'), 'The update that shows now counts through December 2');
        $spend('2026-12-15');
        $this->assertSame(0, $at('2026-12-16 08:00'), 'This one counts through December 8');
    }

    /** With too few people for any update, it isn't kept from them for good: their month opens on the 5th. */
    public function test_it_never_waits_past_the_fifth(): void
    {
        $few = Employer::create(['name' => 'Small Test Employer', 'district_id' => $this->employer->district_id, 'monthly_allowance_cents' => 5000]);
        $person = Employee::create(['employer_id' => $few->id, 'display_name' => 'Test Person']);
        app(CreditLedger::class)->purchase($few, 9000, 'SMALL-1');
        app(CreditLedger::class)->allocate($few, $person, 9000);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(88, 'hold'));
        $this->deny(app(RedemptionService::class)->redeem($person->fresh(), $this->grind, 9000), DenialReason::SuspectedAbuse);

        $this->travelTo(Carbon::parse('2026-11-04 23:59', 'America/New_York'));
        $this->assertSame([9000, 0], [$few->balanceCents(), $few->readyCents()]);
        $this->travelTo(Carbon::parse('2026-11-05 00:00', 'America/New_York'));
        $this->assertSame(9000, $few->readyCents());
    }

    public function test_no_returned_line_when_nothing_was_denied_to_the_employer(): void
    {
        $this->deny($this->heldRedemption('Alex Moreau', 4000), DenialReason::NoPurchase);
        $this->signIn(Role::EmployerAdmin);

        $this->get('/employer')->assertOk()
            ->assertDontSee('returned from')
            ->assertDontSee('data-returned-credit', false)
            ->assertDontSee('Purchases and returned credit');
    }

    public function test_returned_credit_stays_stripe_funded_when_given_out_and_spent_again(): void
    {
        $this->fakeStripe();
        $ledger = app(CreditLedger::class);
        $purchase = $ledger->requestPurchase($this->employer, 5000, 'MPG-STRIPE-RET');
        $purchase->update(['payment_token' => 'tok-ret']);
        $ledger->markPurchasePaidByStripe($purchase, 'pi_test_ret', 'ch_test_ret', 5000, 'usd');
        $this->stripe->accounts['acct_test_FG'] = ['id' => 'acct_test_FG'];
        app(StripeOnboarding::class)->apply($this->grind, $this->stripe->completeOnboarding('acct_test_FG'));

        // Held, then denied: no payout row, so the Stripe payment's money is still unclaimed.
        $this->deny($this->heldRedemption('Alex Moreau', 4000), DenialReason::SuspectedAbuse);
        $this->assertSame(5000, $purchase->fresh()->unclaimedCents());
        $this->assertSame([], $this->stripe->callsOf('transfer'));

        // Given out again and spent at a merchant: it transfers through Stripe from the same payment.
        $other = Employee::where('display_name', 'Taylor Brennan')->firstOrFail();
        $ledger->allocate($this->employer, $other, 4000);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(10, 'clear'));
        $redemption = app(RedemptionService::class)->redeem($other->fresh(), $this->grind, 3837);

        $payout = MerchantPayout::where('redemption_id', $redemption->id)->sole();
        $this->assertSame(MerchantPayout::STATUS_SENT, $payout->status);
        $this->assertSame($purchase->id, $payout->credit_purchase_id);
        [$transfer] = $this->stripe->callsOf('transfer');
        $this->assertSame(['ch_test_ret', 'MPG-STRIPE-RET', 3837], [$transfer['source_transaction'], $transfer['transfer_group'], $transfer['amount']]);
        $this->assertSame(5000 - 3837, $purchase->fresh()->unclaimedCents());

        $this->stripe->paymentIntents = [[
            'id' => 'pi_test_ret', 'status' => 'succeeded', 'amount' => 5000, 'amount_received' => 5000, 'currency' => 'usd',
            'metadata' => ['lg_purchase_token' => 'tok-ret'],
        ]];
        $this->stripe->balance = ['available' => [['amount' => 5000 - 3837, 'currency' => 'usd']], 'pending' => [['amount' => 0, 'currency' => 'usd']]];
        $this->signIn(Role::PlatformAdmin);
        $this->get('/admin/reconciliation')->assertOk()->assertSee('data-reconciled="yes"', false);

        $purchased = (int) CreditPurchase::whereIn('status', CreditPurchase::PAID_STATUSES)->sum('amount_cents');
        $paidOut = (int) MerchantPayout::paid()->sum('amount_cents');
        $held = (int) Redemption::where('status', Redemption::STATUS_UNDER_REVIEW)->sum('amount_cents');
        $this->assertSame($purchased - $paidOut - $held, (int) CreditLedgerEntry::sum('amount_cents'));
    }
}
