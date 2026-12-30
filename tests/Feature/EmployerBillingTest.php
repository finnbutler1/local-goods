<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Correction;
use App\Models\CreditLedgerEntry as E;
use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Corrections\CorrectionDecisions;
use App\Services\CreditLedger;
use App\Services\Reports\EmployerBilling;
use App\Services\Reports\Measures;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/** Billing (ADR 0061): every purchase, and totals that match the ledger after every kind of refund and dispute. */
class EmployerBillingTest extends TestCase
{
    use MakesCorrections, MakesDashboardRefunds, RefreshDatabase, SeedsOnAFixedDate, UsesFakeStripe;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->fakeStripe();
        $this->newEmployer();
        $this->hr = User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create();
        OrganizationMembership::ensure($this->hr, Role::EmployerAdmin, $this->acme);
    }

    /** The totals, next to the ledger lines and to the sum of the rows. */
    private function assertAgrees(string $after, Employer $employer): array
    {
        $totals = (new EmployerBilling($employer))->totals();
        $paid = CreditPurchase::where('employer_id', $employer->id)->whereIn('status', CreditPurchase::PAID_STATUSES)->get();
        $rows = $paid->map(EmployerBilling::of(...));
        $this->assertSame([$rows->sum('total'), $rows->sum('back')], [$totals['paid'], $totals['back']], "{$after}: the rows add up to the totals");
        $this->assertSame((int) E::where('employer_id', $employer->id)->where('type', E::TYPE_PURCHASE)->sum('amount_cents'), $totals['credits'], $after);
        $this->assertSame((int) E::whereIn('credit_purchase_id', $paid->pluck('id'))->whereIn('type', E::PURCHASE_FEE_TYPES)->sum('amount_cents'), $totals['fees'], $after);
        // Whatever is left of the money for credits is somewhere the ledger can name.
        $credits = Measures::employer($employer)->credits();
        $feesLeft = $totals['net'] - ($credits[Measures::BOUGHT] - $credits[Measures::REFUNDED] - $credits[Measures::REFUND_ON_ITS_WAY]);
        $this->assertSame($credits[Measures::SPENT] + $credits[Measures::WAITING] + $credits[Measures::WITH_EMPLOYEES] + $credits[Measures::NOT_GIVEN] - $credits[Measures::SHORT_OPEN] - $credits[Measures::SHORT_COVERED],
            $totals['net'] - $feesLeft, "{$after}: the ledger adds up");

        return $totals;
    }

    private function askRefund(int $cents): Correction
    {
        $this->travel(1)->minutes();
        $request = Correction::create(['type' => Correction::TYPE_EMPLOYER_REFUND, 'status' => Correction::STATUS_REQUESTED,
            'open_key' => Correction::openKeyFor(Correction::TYPE_EMPLOYER_REFUND, $this->acme->id), 'requested_by_role' => Role::EmployerAdmin->value,
            'reason_category' => 'bought_too_much', 'employer_id' => $this->acme->id]);

        return app(CorrectionDecisions::class)->approveEmployerRefund($request, $this->admin(), 'Example reason (synthetic).', $cents);
    }

    public function test_the_totals_match_the_ledger_after_every_kind_of_purchase_refund_and_dispute(): void
    {
        config(['payments.platform_fee_percent' => '2.5']);
        $first = $this->buy(40000);
        $this->assertSame(['credits' => 40000, 'fees' => 1000, 'paid' => 41000, 'back' => 0, 'on_its_way' => 0, 'net' => 41000], $this->assertAgrees('Bought', $this->acme));

        $second = $this->buy(20000);
        [$pending] = $this->unpaid(5000);
        [$cancelled] = $this->unpaid(7000);
        CreditPurchase::cancelIfPending($cancelled->id);
        $this->assertSame(61500, $this->assertAgrees('Pending and cancelled count for nothing', $this->acme)['paid']);
        $this->give(10000);
        $this->spend(1200);

        $correction = $this->askRefund(5000);
        $this->assertSame([0, 5000], array_values(array_intersect_key($this->assertAgrees('Refund on its way', $this->acme), ['back' => 1, 'on_its_way' => 1])));
        $this->postWebhook($this->stripeEvent('refund.created', collect($this->stripe->refunds)->last()))->assertOk();
        $this->assertSame([5000, 0], array_values(array_intersect_key($this->assertAgrees('Refund done', $this->acme), ['back' => 1, 'on_its_way' => 1])));
        $this->assertSame(Correction::STATUS_COMPLETED, $correction->fresh()->status);

        // A whole payment refunded in the Dashboard, its fee too; then a dispute, won; then one, lost.
        $third = $this->buy(10000);
        $this->tell($this->dashboardRefund($third, 10250));
        $this->assertSame(15250, $this->assertAgrees('Refunded in the Dashboard, fee included', $this->acme)['back']);
        $won = $this->dispute($first, 41000);
        $this->tellDispute($won);
        $this->assertSame(56250, $this->assertAgrees('Disputed', $this->acme)['back']);
        $this->won($won);
        $this->assertSame(15250, $this->assertAgrees('Dispute won', $this->acme)['back']);

        $page = $this->actingAs($this->hr)->get(route('employer.billing'))->assertOk()->assertSee('Test mode: no real money was charged.')
            ->assertSee('Pending: not paid yet')->assertSee('Cancelled: nothing paid')->assertSee('Dispute settled in your favor')->assertSee('Refunds you asked for')->assertSee('Completed');
        $this->assertSame(5, substr_count($page->getContent(), 'data-billing-row='), 'Every purchase is there');
        $page->assertSee(route('employer.billing.receipt', $second))->assertDontSee(route('employer.billing.receipt', $pending));

        $this->get(route('employer.billing.receipt', $second))->assertOk()
            ->assertSeeInOrder(['Receipt '.$second->reference, 'Test mode: no real money was charged.', 'Example Employer', 'Card, in Stripe test mode',
                'Credits for your employees', '$200.00', 'Platform fee', '$5.00', 'Total paid', '$205.00', 'Unspent credits refunded to the card', '$50.00', 'Total paid, less what went back', '$155.00', 'It is not a tax invoice']);
        foreach ([$pending, $cancelled] as $unpaid) {
            $this->get(route('employer.billing.receipt', $unpaid))->assertNotFound();
        }
    }

    public function test_the_demo_employer_adds_up_and_its_simulated_receipt_says_so(): void
    {
        $demo = Employer::where('is_demo', true)->orderBy('id')->firstOrFail();
        $this->assertAgrees('The seed', $demo);
        $hr = User::factory()->role(Role::EmployerAdmin)->withoutMembership()->create();
        OrganizationMembership::ensure($hr, Role::EmployerAdmin, $demo);
        $this->actingAs($hr);
        $purchase = CreditPurchase::where('employer_id', $demo->id)->orderBy('id')->firstOrFail();
        $this->get(route('employer.billing'))->assertOk()->assertSee('Paid (simulated)');
        $this->get(route('employer.billing.receipt', $purchase))->assertOk()->assertSee('Simulated: no card was used')->assertDontSee('Card, in Stripe test mode');
    }

    public function test_another_employers_receipt_is_not_there_and_looking_writes_nothing(): void
    {
        $theirs = CreditPurchase::where('employer_id', '!=', $this->acme->id)->orderBy('id')->firstOrFail();
        $this->actingAs($this->hr);
        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (preg_match('/^(insert|update|delete)/i', $q->sql) && ! preg_match('/sessions|last_seen_at/', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        $this->get(route('employer.billing.receipt', $theirs))->assertNotFound();
        $this->get(route('employer.billing'))->assertOk()->assertSee('No purchases yet.');
        $this->assertSame([], $writes);
    }

    public function test_a_judge_sees_no_fee_and_no_receipt_that_has_one(): void
    {
        config(['payments.platform_fee_percent' => '2.5']);
        $demo = Employer::where('is_demo', true)->orderBy('id')->firstOrFail();
        $without = CreditPurchase::where('employer_id', $demo->id)->orderBy('id')->firstOrFail();
        $with = $this->buy(40000, $demo);
        $this->signIn(Role::Judge);
        $this->get(route('employer.billing'))->assertOk()->assertSee('$400.00')->assertDontSee('$10.00')->assertDontSee('$410.00')->assertDontSee('>Fees<', false)
            ->assertDontSee(route('employer.billing.receipt', $with))->assertSee(route('employer.billing.receipt', $without));
        $this->get(route('employer.billing.receipt', $with))->assertNotFound();
        $this->get(route('employer.billing.receipt', $without))->assertOk();
    }

    public function test_the_employer_fee_is_a_line_of_its_own(): void
    {
        config(['payments.employer_platform_fee_enabled' => 'true']);
        $purchase = app(CreditLedger::class)->requestPurchase($this->acme, 10000, 'EX-FEE');
        $purchase->forceFill(['employer_fee_cents' => 400, 'employer_fee_employees' => 2, 'employer_fee_unit_cents' => 200, 'employer_fee_month' => '2026-10'])->save();
        $this->assertSame(['Credits for your employees', 'Platform fee for October 2026: 2 participating employees × $2.00'], array_column(EmployerBilling::of($purchase->fresh())['lines'], 'label'));
    }
}
