<?php

namespace App\Services\Reports;

use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Services\Districts\ShopStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A shop's own report (ADR 0060): its sales, how many customers came back,
 * and its payouts. Customers are counts only, and only when neither side is
 * 1 to 4 people. Never a promise of when a payout arrives.
 */
final class ShopReport
{
    /** Months in the "by month" bars. */
    private const MONTHS = 6;

    private Measures $measures;

    private Carbon $now;

    private Collection $all;

    public function __construct(private Merchant $merchant, private bool $showFees, ?Carbon $now = null)
    {
        $this->measures = Measures::shop($merchant);
        $this->now = ($now ?? now())->copy()->setTimezone(config('fraud.timezone'));
        $this->all = $this->measures->spending(null, $this->now->copy()->addSecond());
    }

    /** @return list<Period> */
    public function choices(): array
    {
        return Period::choices($this->all->first()?->at, $this->now);
    }

    public function for(Period $period, string $honesty): Report
    {
        return new Report('Shop report', $this->merchant->name, $period, $this->summary($period), Report::liveStatus($period, $this->now), $honesty, array_values(array_filter([
            $this->sales($period), $this->customers($period), $this->months($period), $this->change($period), $this->paid($period), $this->owedNow(),
        ])));
    }

    private function in(Period $period): Collection
    {
        return $this->all->filter(fn ($row) => $row->at->gte($period->start) && $row->at->lt($period->end()));
    }

    /** How many customers is said only when both groups of customers show. */
    private function summary(Period $period): string
    {
        $rows = $this->in($period);
        $payments = $rows->where('refund', false);
        if ($payments->isEmpty()) {
            return "No sales through Local Goods this {$period->unit()}".($period->isOpen($this->now) ? '.' : ' so far.');
        }
        [$first, $back] = $this->newAndBack($period);
        $people = self::safe($first, $back) ? Report::counted($first + $back, 'customer') : 'Customers';

        return ($period->isOpen($this->now) ? $people : 'So far, '.lcfirst($people)).' made '.Report::counted($payments->count(), 'payment').' at your shop, spending '
            .Report::dollars((int) $rows->sum('cents')).($rows->contains('refund', true) ? ' after refunds.' : '.');
    }

    /** @return array{0: int, 1: int} customers here for the first time, and those who paid here before the period */
    private function newAndBack(Period $period): array
    {
        $here = $this->in($period)->where('refund', false)->pluck('employee_id')->unique();
        $before = $this->all->where('refund', false)->filter(fn ($row) => $row->at->lt($period->start))->pluck('employee_id')->flip();
        $first = $here->reject(fn ($id) => $before->has($id))->count();

        return [$first, $here->count() - $first];
    }

    /** Whether two groups of customers may be shown: each is nobody, or 5 people or more. */
    private static function safe(int ...$groups): bool
    {
        return collect($groups)->every(fn (int $n) => $n === 0 || $n >= SmallGroups::MINIMUM);
    }

    private function sales(Period $period): array
    {
        $rows = $this->in($period);
        $payments = $rows->where('refund', false);
        $refunded = -(int) $rows->where('refund', true)->sum('cents');

        return Report::section('Sales through Local Goods', 'figures', [
            Report::line('Sales, less refunds', Report::MONEY, (int) $rows->sum('cents'), $payments->isEmpty() ? "No sales this {$period->unit()}." : 'Payments that cleared, with any sales tax you charged.'),
            Report::line('Payments', Report::COUNT, $payments->count(), 'In person and to go.'),
            $refunded === 0 ? null : Report::line('Refunded to customers', Report::MONEY, $refunded, 'Already taken off the sales.'),
        ]);
    }

    private function customers(Period $period): array
    {
        $visits = $this->in($period)->where('refund', false)->countBy('employee_id');
        [$first, $back] = $this->newAndBack($period);
        $again = $visits->filter(fn (int $n) => $n > 1)->count();
        $line = fn (string $label, int $count, bool $show, string $note) => Report::line($label, Report::COUNT, $show ? $count : null, $show ? $note : 'Shown once each group is nobody, or 5 people or more.');

        return Report::section('Customers', 'figures', $visits->isEmpty() ? [] : [
            $line('First time paying with Local Goods', $first, self::safe($first, $back), 'At your shop. They may have been your customers before.'),
            $line('Paid here with Local Goods before', $back, self::safe($first, $back), "Before this {$period->unit()} began."),
            $line('Came back in this period', $again, self::safe($again, $visits->count() - $again), "Paid here more than once this {$period->unit()}, new or not."),
        ], $visits->isEmpty() ? "No customers paid with Local Goods this {$period->unit()}." : null);
    }

    private function months(Period $period): ?array
    {
        $last = Period::month($period->end()->subDay()->min($this->now))->start;
        $months = collect(range(self::MONTHS - 1, 0))->map(fn (int $back) => Period::month($last->copy()->subMonths($back)))
            ->map(fn (Period $m) => [$m, $this->in($m)])->skipUntil(fn (array $m) => $m[1]->isNotEmpty())->values();

        return $months->count() < 2 ? null : Report::section('Sales by month', 'bars', $months->map(fn (array $m) => Report::line(
            $m[0]->label().($m[0]->isOpen($this->now) ? '' : ', so far'), Report::MONEY, (int) $m[1]->sum('cents'), $m[1]->isEmpty() ? 'No sales.' : null))->all(), 'Less refunds.');
    }

    private function change(Period $period): ?array
    {
        if (! $period->isOpen($this->now)) {
            return null;
        }
        $previous = $period->previous();
        [$rows, $before] = [$this->in($period), $this->in($previous)];

        if ($this->all->isEmpty() || $previous->end()->lte($this->all->first()->at)) {
            return Report::nothingEarlier($period);
        }

        return Report::section("Change from {$previous->label()}", 'table', $before->isEmpty() ? [] : [
            Report::line('Sales, less refunds', Report::TEXT, Report::change((int) $rows->sum('cents'), (int) $before->sum('cents'), SmallGroups::people($before))),
            Report::line('Payments', Report::TEXT, number_format($rows->where('refund', false)->count()).', from '.number_format($before->where('refund', false)->count())),
        ], $before->isEmpty() ? "Nothing to compare: no sales that {$period->unit()}." : null);
    }

    private function paid(Period $period): array
    {
        $before = $this->measures->payouts($period->start);
        $after = $this->measures->payouts($period->end()->min($this->now->copy()->addSecond()));
        $fee = $after[Measures::SHOP_FEE] - $before[Measures::SHOP_FEE];

        return Report::section('Paid out to you in '.$period->label(), 'table', [
            Report::line('Payouts sent', Report::MONEY, $after[Measures::PAID_TO_SHOPS] - $before[Measures::PAID_TO_SHOPS], 'Less any money pulled back. It can be for sales of an earlier month.'),
            $this->showFees && $fee !== 0 ? Report::line('Local Goods fee', Report::MONEY, $fee, Measures::meaning(Measures::SHOP_FEE)) : null,
        ]);
    }

    /** What is owed today, whatever month the report is about, and what the waiting part waits for. */
    private function owedNow(): array
    {
        $viaStripe = $this->merchant->owedViaStripeCents();
        $noMoneyYet = (int) $this->merchant->payouts()->where('status', MerchantPayout::STATUS_UNFUNDED)->sum('amount_cents');
        $hold = ShopStatus::payoutHold($this->merchant);
        $waiting = match (true) {
            $viaStripe === 0 => 0,
            $hold !== null || ! $this->merchant->isStripeOnboarded() => $viaStripe,
            default => $noMoneyYet,
        };
        $why = match (true) {
            $hold !== null => $hold,
            ! $this->merchant->isStripeOnboarded() => 'It waits until your Stripe setup is finished. You can do that on your dashboard.',
            default => 'It waits until the money for these sales has arrived.',
        };
        $undecided = $this->measures->waiting();

        return Report::section('Owed to you now', 'table', [
            Report::line('Expected: goes out next', Report::MONEY, $this->measures->payouts()[Measures::OWED_TO_SHOPS] - $waiting, 'We don\'t promise a day.'),
            $waiting === 0 ? null : Report::line('Waiting', Report::MONEY, $waiting, $why),
            $undecided['count'] === 0 ? null : Report::line('Not owed yet: a person is still deciding', Report::MONEY, $undecided['cents'], $undecided['count'] === 1 ? 'One payment. It is owed only if it is approved.' : "{$undecided['count']} payments. Each is owed only if it is approved."),
        ], 'On '.$this->now->format('F j, Y').', whatever month this report is about.');
    }
}
