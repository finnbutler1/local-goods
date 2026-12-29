<?php

namespace App\Services\Reports;

use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Services\EmployerMetrics;
use App\Support\ParticipatingEmployees;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The employer's impact report (ADR 0060). Everything about spending comes
 * from EmployerSpending: held back until enough people have spent, and never
 * about fewer than 5. What the employer did itself (bought, gave out, was
 * refunded) is live. No shop is named.
 */
final class EmployerReport
{
    /** Months in the "by month" bars. */
    private const MONTHS = 6;

    private EmployerSpending $spending;

    private Measures $measures;

    public function __construct(private Employer $employer, private bool $showFees, ?Carbon $now = null)
    {
        $this->spending = new EmployerSpending($employer, $now);
        $this->measures = Measures::employer($employer);
    }

    /** @return list<Period> */
    public function choices(): array
    {
        return Period::choices($this->first(), $this->spending->now());
    }

    /** The employer's first ledger line: nothing can have been spent before it. */
    private function first(): ?Carbon
    {
        $first = DB::table('credit_ledger_entries')->where('employer_id', $this->employer->id)->min('created_at');

        return $first === null ? null : Carbon::parse($first, 'UTC');
    }

    public function for(Period $period, string $honesty): Report
    {
        $now = $this->spending->now();
        $end = $period->end()->min($now->copy()->addSecond());
        ['rows' => $rows, 'left_out' => $leftOut] = $this->rows($period);

        return new Report($this->employer->name, $period, $this->status($period), $honesty, array_values(array_filter([
            $this->glance($period, $end, $rows, $leftOut),
            $this->participation($end, $rows),
            $this->categories($period),
            $this->change($period, $rows),
            $this->months($period),
            $this->whereCreditsAre($period, $end),
            $this->fees($period),
        ])));
    }

    /**
     * The payments that may be counted, and the finished months left out
     * because nobody, or fewer than 5 people, spent. Never says which.
     *
     * @return array{rows: Collection, left_out: list<string>}
     */
    private function rows(Period $period): array
    {
        $months = collect($period->months())->filter(fn (Carbon $m) => $m->lte($this->spending->now()));

        return [
            'rows' => $months->flatMap(fn (Carbon $m) => $this->spending->month($m)['rows']),
            'left_out' => $months->filter(fn (Carbon $m) => $this->spending->isOpen($m) && $this->spending->month($m)['rows']->isEmpty())->map->format('F')->values()->all(),
        ];
    }

    private function status(Period $period): string
    {
        if ($this->spending->instant) {
            return 'Updated right away, because this is a demo with fictional people. On the real site spending updates at most once a day, and only after enough people have spent.';
        }
        if ($period->isOpen($this->spending->now())) {
            return 'Complete.';
        }
        $latest = collect($period->months())->map(fn (Carbon $m) => $this->spending->month($m))->last(fn (array $m) => $m['updated'] !== null);
        $done = collect($period->months())->filter(fn (Carbon $m) => $this->spending->isOpen($m))->map->format('F');
        $complete = 'Complete from '.$period->opensOn()->format('F j, Y').'.';
        $soFar = $done->isEmpty() ? '' : 'Counts all of '.$done->implode(' and ').'. ';

        return $latest === null
            ? $soFar.($done->isEmpty() ? "This {$period->unit()}'s spending" : 'The rest')." isn't ready to show yet: it needs enough people first, so nobody's own spending can be worked out. {$complete}"
            : $soFar.'Updated on '.$latest['updated']->format('F j, Y').', counting payments through '.$latest['through']->copy()->subDay()->format('F j')
                .". Not live, on purpose: it updates at most once a day, after at least 5 more people have spent, so nobody's own spending can be worked out. {$complete}";
    }

    private function glance(Period $period, Carbon $end, Collection $rows, array $leftOut): array
    {
        $before = $this->measures->credits($period->start);
        $after = $this->measures->credits($end);
        $in = fn (string $figure) => $after[$figure] - $before[$figure];
        $why = $leftOut === [] ? null : 'Leaves out '.implode(' and ', $leftOut).': nobody spent, or fewer than 5 people did.';

        return Report::section('Money at a glance', 'figures', [
            Report::line('Credits bought', Report::MONEY, $in(Measures::BOUGHT)),
            Report::line('Given to employees', Report::MONEY, $in(Measures::GIVEN)),
            Report::line('Spending through Local Goods', Report::MONEY, $rows->isEmpty() ? null : (int) $rows->sum('cents'),
                $why ?? ($rows->isEmpty() ? 'Not enough people have spent to show it yet.' : 'Payments that cleared, less refunds by shops, with any sales tax.')),
            ($back = $in(Measures::REFUNDED)) === 0 ? null : Report::line('Refunded to you', Report::MONEY, $back, Measures::meaning(Measures::REFUNDED)),
        ]);
    }

    private function participation(Carbon $end, Collection $rows): array
    {
        $payments = $rows->where('refund', false);
        $given = DB::table('credit_allocations')->where('employer_id', $this->employer->id)->where('allocated_at', '<', $end->copy()->utc())->distinct()->count('employee_id');
        if ($rows->isEmpty()) {
            return Report::section('Participation', 'figures', [Report::line('Employees given credits so far', Report::COUNT, $given)], 'Nothing to show about spending: nobody spent, or fewer than 5 people have.');
        }
        $people = SmallGroups::people($rows);

        return Report::section('Participation', 'figures', [
            Report::line('Employees who spent', Report::COUNT, $people, 'Out of '.number_format($given).' given credits by then'.($given > 0 ? ' ('.round(100 * $people / $given).'%).' : '.')),
            Report::line('Payments', Report::COUNT, $payments->count(), 'In person and to go. One refunded later still counts.'),
            Report::line('Local shops used', Report::COUNT, $payments->pluck('merchant_id')->unique()->count(), 'How many, never which.'),
        ]);
    }

    /** Finished periods only. A quarter adds up its months, and a kind one of them had to hide goes to Other. */
    private function categories(Period $period): ?array
    {
        if (! $period->isOpen($this->spending->now())) {
            return null;
        }
        $months = collect($period->months())->map(fn (Carbon $m) => $this->spending->month($m)['rows'])->filter->isNotEmpty();
        $split = $months->map(fn (Collection $rows) => collect(EmployerMetrics::categories($rows))->pluck('cents', 'label'));
        $total = (int) $months->sum(fn (Collection $rows) => $rows->sum('cents'));
        $shown = $split->isEmpty() ? collect() : $split->flatMap(fn (Collection $m) => $m->keys())->unique()->reject('Other')
            ->filter(fn (string $label) => $split->every(fn (Collection $m) => $m->has($label)))
            ->mapWithKeys(fn (string $label) => [$label => (int) $split->sum(fn (Collection $m) => $m[$label])])->sortDesc();
        $other = $total - (int) $shown->sum();
        $lines = $shown->map(fn (int $cents, string $label) => Report::line($label, Report::MONEY, $cents))->values()
            ->when($shown->isNotEmpty() && $other !== 0, fn ($lines) => $lines->push(Report::line('Other', Report::MONEY, $other, 'Kinds of shop with too few people to show alone.')))->all();

        return Report::section('Spending by kind of shop', 'bars', $lines, $lines === [] ? 'Nothing to show: no spending, or too few people to split it.' : null);
    }

    private function change(Period $period, Collection $rows): ?array
    {
        if (! $period->isOpen($this->spending->now())) {
            return null;
        }
        $previous = $period->previous();
        ['rows' => $before, 'left_out' => $leftOut] = $this->rows($previous);
        if ($rows->isEmpty() || $before->isEmpty() || $leftOut !== [] || $this->rows($period)['left_out'] !== []) {
            return Report::section("Change from {$previous->label()}", 'table', [], 'Nothing to compare: one of the two has no spending to show.');
        }

        return Report::section("Change from {$previous->label()}", 'table', [
            Report::line('Spending through Local Goods', Report::TEXT, Report::change((int) $rows->sum('cents'), (int) $before->sum('cents'), SmallGroups::people($before))),
            Report::line('Employees who spent', Report::TEXT, self::people(SmallGroups::people($rows), SmallGroups::people($before))),
        ]);
    }

    private static function people(int $now, int $before): string
    {
        return number_format($now).', from '.number_format($before);
    }

    private function months(Period $period): ?array
    {
        $last = Period::month($period->end()->subDay());
        $months = collect(range(self::MONTHS - 1, 0))->map(fn (int $back) => $last->start->copy()->subMonths($back))
            ->filter(fn (Carbon $m) => $this->spending->isOpen($m))->map(fn (Carbon $m) => [$m, $this->spending->month($m)['rows']]);
        $months = $months->skipUntil(fn (array $m) => $m[1]->isNotEmpty())->values();

        return $months->count() < 2 ? null : Report::section('Spending by month', 'bars', $months->map(fn (array $m) => Report::line($m[0]->format('F Y'), Report::MONEY, $m[1]->isEmpty() ? null : (int) $m[1]->sum('cents'),
            $m[1]->isEmpty() ? 'Nobody spent, or fewer than 5 people did.' : null))->all(), 'Finished months.');
    }

    /** Both sides add up to what was bought (Measures::BOUGHT_SUM), with what can't be shown inside "with employees". */
    private function whereCreditsAre(Period $period, Carbon $end): array
    {
        $credits = $this->measures->credits($end);
        $spent = 0;
        for ($month = Period::month($this->first() ?? $end)->start; $month->lt($end); $month = $month->copy()->addMonth()) {
            $spent += (int) $this->spending->month($month)['rows']->sum('cents');
        }
        $missing = $credits[Measures::SHORT_OPEN] + $credits[Measures::SHORT_COVERED];
        $rest = $credits[Measures::BOUGHT] + $missing - $spent - $credits[Measures::NOT_GIVEN] - $credits[Measures::REFUNDED] - $credits[Measures::REFUND_ON_ITS_WAY];
        $if = fn (string $figure, string $label) => $credits[$figure] === 0 ? null : Report::line($label, Report::MONEY, $credits[$figure], Measures::meaning($figure));

        return Report::section('Where all your credits are, '.($period->isOpen($this->spending->now()) ? 'at the end of '.$period->label() : 'now'), 'table', [
            Report::line('Credits bought, in all', Report::MONEY, $credits[Measures::BOUGHT]),
            $if(Measures::SHORT_OPEN, 'Plus: still missing'),
            $if(Measures::SHORT_COVERED, 'Plus: covered by Local Goods'),
            Report::line('Spent, as far as it can be shown', Report::MONEY, $spent),
            Report::line('Still with employees, or not shown yet', Report::MONEY, $rest, 'Credits in wallets, payments waiting for a person, and spending too recent or by too few people to show.'),
            Report::line('Not given out', Report::MONEY, $credits[Measures::NOT_GIVEN], 'With any credit returned from a payment that was not approved.'),
            $if(Measures::REFUNDED, 'Refunded to you'),
            $if(Measures::REFUND_ON_ITS_WAY, 'Refund on its way to you'),
            $if(Measures::SHORT_COLLECTED, 'Of what was refunded: made up by you later'),
        ], $credits[Measures::SHORT_OPEN] > 0 ? 'Some money went back to your card for credits already given out. Until that is settled, giving new credits is paused.' : null);
    }

    private function fees(Period $period): ?array
    {
        $paid = CreditPurchase::where('employer_id', $this->employer->id)->whereIn('status', CreditPurchase::PAID_STATUSES)
            ->where('purchased_at', '>=', $period->start->copy()->utc())->where('purchased_at', '<', $period->end()->utc())->get();
        $cents = (int) $paid->sum(fn (CreditPurchase $p) => $p->feeCents());

        return ! $this->showFees || $cents === 0 ? null : Report::section('Local Goods fees', 'table', [
            Report::line('Fees paid with your purchases', Report::MONEY, $cents, 'On top of the credits, and not in any figure above.'),
            Report::line('Participating employees in '.$this->countedMonth($period)->format('F Y'), Report::COUNT, ParticipatingEmployees::inMonth($this->employer, $this->countedMonth($period)),
                'Employees who received credits that month. The fee is worked out from it.'),
        ]);
    }

    /** The fee of a month's first purchase counts the month before. */
    private function countedMonth(Period $period): Carbon
    {
        return Period::month($period->end()->subDay())->previous()->start;
    }
}
