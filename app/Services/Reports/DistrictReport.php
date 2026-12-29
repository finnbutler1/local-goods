<?php

namespace App\Services\Reports;

use App\Models\District;
use App\Models\Merchant;
use App\Services\EmployerMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The BID's impact report (ADR 0060): the district's spending, shops and
 * people. Live, unlike an employer's: a BID admin already sees payments to
 * decide on them. Still never a table by employer, a figure about fewer than
 * 5 people, or anything about what Local Goods earned.
 */
final class DistrictReport
{
    /** Months in the "by month" bars. */
    private const MONTHS = 6;

    private const FEW = 'Fewer than 5 people spent, so the amount is not shown.';

    private Measures $measures;

    private Carbon $now;

    /** Every payment and shop refund there is, oldest first. */
    private Collection $all;

    public function __construct(private District $district, private string $name, ?Carbon $now = null)
    {
        $this->measures = Measures::district($district);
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
        return new Report($this->name, $period, Report::liveStatus($period, $this->now), $honesty, array_values(array_filter([
            $this->spending($period),
            $this->whoTookPart($period),
            $this->months($period),
            $this->change($period),
            $this->categories($period),
            $this->newShops($period),
        ])));
    }

    private function in(Period $period): Collection
    {
        return $this->all->filter(fn ($row) => $row->at->gte($period->start) && $row->at->lt($period->end()));
    }

    private function spending(Period $period): array
    {
        $rows = $this->in($period);
        $payments = $rows->where('refund', false);
        $few = $payments->isNotEmpty() && ! SmallGroups::enough($rows);

        return Report::section('Spending', 'figures', [
            Report::line('Spending through Local Goods', Report::MONEY, $few ? null : (int) $rows->sum('cents'), match (true) {
                $few => self::FEW,
                $payments->isEmpty() => "No spending this {$period->unit()}.",
                default => 'Payments at independent shops and services that cleared, less refunds, with any sales tax. Some of it may have been spent there anyway.',
            }),
            Report::line('Payments', Report::COUNT, $payments->count(), 'In person and to go. One refunded later still counts.'),
        ]);
    }

    private function whoTookPart(Period $period): array
    {
        $payments = $this->in($period)->where('refund', false);
        $end = $period->end()->min($this->now->copy()->addSecond());
        $could = $this->measures->couldSpend($period->start, $end);
        $employers = DB::table('employers')->where('district_id', $this->district->id)->where('created_at', '<', $end->copy()->utc())->count();

        return Report::section('Who took part', 'figures', [
            Report::line('Shops with a sale', Report::COUNT, $payments->pluck('merchant_id')->unique()->count()),
            Report::line('Employers whose staff spent', Report::COUNT, $payments->pluck('employer_id')->unique()->count(), $employers > 0 ? 'Out of '.number_format($employers).' in the program.' : null),
            Report::line('Employees who spent', Report::COUNT, $people = $payments->pluck('employee_id')->unique()->count(),
                'Out of '.number_format($could).' who had credits to spend'.($could > 0 ? ' ('.round(100 * min($people, $could) / $could).'%).' : '.')),
        ]);
    }

    private function months(Period $period): ?array
    {
        $last = Period::month($period->end()->subDay()->min($this->now))->start;
        $months = collect(range(self::MONTHS - 1, 0))->map(fn (int $back) => Period::month($last->copy()->subMonths($back)))
            ->map(fn (Period $m) => [$m, $this->in($m)])->skipUntil(fn (array $m) => $m[1]->isNotEmpty())->values();

        return $months->count() < 2 ? null : Report::section('Spending by month', 'bars', $months->map(function (array $m) {
            [$month, $rows] = $m;
            $few = $rows->isNotEmpty() && ! SmallGroups::enough($rows);

            return Report::line($month->label().($month->isOpen($this->now) ? '' : ', so far'), Report::MONEY, $few ? null : (int) $rows->sum('cents'), $few ? self::FEW : ($rows->isEmpty() ? 'No spending.' : null));
        })->all());
    }

    private function change(Period $period): ?array
    {
        if (! $period->isOpen($this->now)) {
            return null;
        }
        $previous = $period->previous();
        [$rows, $before] = [$this->in($period), $this->in($previous)];
        $heading = "Change from {$previous->label()}";
        if (! SmallGroups::enough($rows) || ! SmallGroups::enough($before)) {
            return Report::section($heading, 'table', [], 'Nothing to compare: one of the two has no spending, or fewer than 5 people.');
        }
        $count = fn (string $of, Collection $in) => $in->where('refund', false)->pluck($of)->unique()->count();
        $words = fn (string $of) => number_format($count($of, $rows)).', from '.number_format($count($of, $before));

        return Report::section($heading, 'table', [
            Report::line('Spending through Local Goods', Report::TEXT, Report::change((int) $rows->sum('cents'), (int) $before->sum('cents'), SmallGroups::people($before))),
            Report::line('Shops with a sale', Report::TEXT, $words('merchant_id')),
            Report::line('Employees who spent', Report::TEXT, $words('employee_id')),
        ]);
    }

    private function categories(Period $period): ?array
    {
        $lines = array_map(fn (array $c) => Report::line($c['label'], Report::MONEY, $c['cents']), EmployerMetrics::categories($this->in($period)));

        return ! $period->isOpen($this->now) ? null
            : Report::section('Spending by kind of shop', 'bars', $lines, $lines === [] ? 'Nothing to show: no spending, or too few people to split it.' : null);
    }

    /** New: its first day here, the day it went live or its first sale, whichever came first, is in the period. */
    private function newShops(Period $period): array
    {
        $first = $this->all->where('refund', false)->groupBy('merchant_id')->map(fn (Collection $rows) => $rows->min('at'));
        $new = Merchant::inDistrict($this->district)->orderBy('name')->get(['id', 'name', 'live_at'])
            ->map(fn (Merchant $m) => [$m->name, collect([$m->live_at, $first->get($m->id)])->filter()->min()])
            ->filter(fn (array $m) => $m[1] !== null && $m[1]->gte($period->start) && $m[1]->lt($period->end()))->sortBy(fn (array $m) => $m[1]->timestamp);

        return Report::section('New shops', 'table', $new->map(fn (array $m) => Report::line($m[0], Report::TEXT, 'Since '.$m[1]->copy()->setTimezone(config('fraud.timezone'))->format('F j, Y')))->all(),
            $new->isEmpty() ? "No new shops this {$period->unit()}." : 'Shops that started taking credits, by the day they went live or first had a sale.');
    }
}
