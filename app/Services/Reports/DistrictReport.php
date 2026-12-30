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
 * people. Never a table by employer, a figure about fewer than 5 people, or
 * anything about what Local Goods earned. While fewer than 3 separate employers'
 * people spend it follows the employer's hiding rules (DistrictSpending),
 * because it could reach one of them.
 */
final class DistrictReport
{
    /** Months in the "by month" bars. */
    private const MONTHS = 6;

    private const NOTHING = 'Nobody spent, or fewer than 5 people did.';

    private Measures $measures;

    private DistrictSpending $spending;

    private Carbon $now;

    public function __construct(private District $district, private string $name, ?Carbon $now = null)
    {
        $this->measures = Measures::district($district);
        $this->spending = new DistrictSpending($district, $now);
        $this->now = $this->spending->now();
    }

    /** @return list<Period> */
    public function choices(): array
    {
        return Period::choices($this->first(), $this->now);
    }

    /** The first ledger line of the district's employers: nothing can have been spent before it. */
    private function first(): ?Carbon
    {
        $first = DB::table('credit_ledger_entries')->whereIn('employer_id', DB::table('employers')->where('district_id', $this->district->id)->select('id'))->min('created_at');

        return $first === null ? null : Carbon::parse($first, 'UTC');
    }

    public function for(Period $period, string $honesty): Report
    {
        ['rows' => $rows, 'left_out' => $leftOut] = $this->rows($period);

        return new Report('District report', $this->name, $period, Report::spendingSummary($rows, $period->isOpen($this->now), $leftOut), $this->status($period), $honesty, array_values(array_filter([
            $this->spending($period, $rows, $leftOut),
            $this->whoTookPart($period, $rows),
            $this->months($period),
            $this->change($period, $rows, $leftOut),
            $this->categories($period),
            $this->newShops($period),
        ])));
    }

    /** @return Collection<int, Carbon> the first day of each of its months so far */
    private function monthsOf(Period $period): Collection
    {
        return collect($period->months())->filter(fn (Carbon $m) => $m->lte($this->now))->values();
    }

    /** Fewer than 3 separately run employers' people spent in one of its months. */
    private function few(Period $period): bool
    {
        return $this->monthsOf($period)->contains(fn (Carbon $m) => $this->spending->month($m)['few']);
    }

    /**
     * The payments that may be counted, and the finished months left out
     * because nobody, or fewer than 5 people, spent. Never says which.
     *
     * @return array{rows: Collection, left_out: list<string>}
     */
    private function rows(Period $period): array
    {
        $months = $this->monthsOf($period);

        return [
            'rows' => $months->flatMap(fn (Carbon $m) => $this->spending->month($m)['rows']),
            'left_out' => $months->filter(fn (Carbon $m) => Period::month($m)->isOpen($this->now) && $this->spending->month($m)['rows']->isEmpty())->map->format('F')->values()->all(),
        ];
    }

    private function status(Period $period): string
    {
        if ($period->isOpen($this->now) || ! $this->few($period)) {
            return Report::liveStatus($period, $this->now);
        }
        if ($this->spending->instant) {
            return Report::INSTANT;
        }
        $updated = $this->monthsOf($period)->map(fn (Carbon $m) => $this->spending->month($m)['updated'])->filter()->max();

        return ($updated === null ? 'Not all of it is ready to show yet' : 'Updated on '.$updated->format('F j, Y'))
            .'. Not live, on purpose, while fewer than 3 employers take part (employers with a shared manager count as one): each employer\'s part updates at most once a day, after at least 5 more of its people have spent, to help keep each person\'s spending private. Complete from '.$period->opensOn()->format('F j, Y').'.';
    }

    private function spending(Period $period, Collection $rows, array $leftOut): array
    {
        $leftOut = $leftOut === [] ? '' : ' Leaves out '.implode(' and ', $leftOut).': nobody spent, or fewer than 5 people did.';

        return Report::section('Spending', 'figures', $rows->isEmpty() ? [] : [
            Report::line('Spending through Local Goods', Report::MONEY, (int) $rows->sum('cents'), 'Payments at independent shops and services that cleared, less refunds, with any sales tax. Some of it may have been spent there anyway.'.$leftOut),
            Report::line('Payments', Report::COUNT, $rows->where('refund', false)->count(), 'In person and to go. One refunded later still counts.'),
        ], match (true) {
            $rows->isEmpty() => $period->isOpen($this->now) ? self::NOTHING : 'Not enough people have spent to show it yet.',
            $this->few($period) => 'An employer is left out of any month when fewer than 5 of its people spent.',
            default => null,
        });
    }

    private function whoTookPart(Period $period, Collection $rows): array
    {
        $end = $period->end()->min($this->now->copy()->addSecond());
        $employers = DB::table('employers')->where('district_id', $this->district->id);
        $given = fn () => DB::table('credit_allocations')->whereIn('employer_id', $employers->clone()->select('id'))->where('allocated_at', '<', $end->copy()->utc())->distinct()->count('employee_id');
        if ($rows->isEmpty()) {
            return Report::section('Who took part', 'figures', [Report::line('Employees given credits so far', Report::COUNT, $given())]);
        }
        $payments = $rows->where('refund', false);
        $in = $employers->clone()->where('created_at', '<', $end->copy()->utc())->count();
        $people = SmallGroups::people($rows);
        [$could, $who] = $this->few($period) ? [$given(), 'given credits by then'] : [$this->measures->couldSpend($period->start, $end), 'who had credits to spend'];

        return Report::section('Who took part', 'figures', [
            Report::line('Shops with a sale', Report::COUNT, $payments->pluck('merchant_id')->unique()->count()),
            Report::line('Employers whose staff spent', Report::COUNT, $payments->pluck('employer_id')->unique()->count(), $in > 0 ? 'Out of '.number_format($in).' in the program.' : null),
            Report::line('Employees who spent', Report::COUNT, $people, 'Out of '.number_format($could).' '.$who.($could > 0 ? ' ('.round(100 * min($people, $could) / $could).'%).' : '.')),
        ]);
    }

    private function months(Period $period): ?array
    {
        $last = Period::month($period->end()->subDay()->min($this->now))->start;
        $months = collect(range(self::MONTHS - 1, 0))->map(fn (int $back) => Period::month($last->copy()->subMonths($back)))
            ->map(fn (Period $m) => [$m, $this->spending->month($m->start)['rows']])->skipUntil(fn (array $m) => $m[1]->isNotEmpty())->values();

        return $months->count() < 2 ? null : Report::section('Spending by month', 'bars', $months->map(function (array $m) {
            [$month, $rows] = $m;
            $open = $month->isOpen($this->now);

            return Report::line($month->label().($open ? '' : ', so far'), Report::MONEY, $rows->isEmpty() ? null : (int) $rows->sum('cents'), $rows->isNotEmpty() ? null : ($open ? self::NOTHING : 'Not ready to show yet.'));
        })->all());
    }

    private function change(Period $period, Collection $rows, array $leftOut): ?array
    {
        if (! $period->isOpen($this->now)) {
            return null;
        }
        $previous = $period->previous();
        if ($previous->end()->lte($this->first() ?? $this->now)) {
            return Report::nothingEarlier($period);
        }
        ['rows' => $before, 'left_out' => $leftOutBefore] = $this->rows($previous);
        $heading = "Change from {$previous->label()}";
        if ($rows->isEmpty() || $before->isEmpty() || $leftOut !== [] || $leftOutBefore !== []) {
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
        if (! $period->isOpen($this->now)) {
            return null;
        }
        $lines = array_map(fn (array $c) => Report::line($c['label'], Report::MONEY, $c['cents'], $c['label'] === 'Other' ? Report::OTHER : null),
            EmployerMetrics::categories($this->monthsOf($period)->flatMap(fn (Carbon $m) => $this->spending->month($m)['parts'])));

        return Report::section('Spending by kind of shop', 'bars', $lines, $lines === [] ? 'Nothing to show: no spending, or too few people to split it.' : null);
    }

    /**
     * New: its first day here, the day it went live or its first sale,
     * whichever came first, is in the period. While few employers take part,
     * a real shop's first sale is never the reason: it is one person's.
     */
    private function newShops(Period $period): array
    {
        $first = $this->spending->all->where('refund', false)->groupBy('merchant_id')->map(fn (Collection $rows) => $rows->min('at'));
        $few = $this->few($period);
        $new = Merchant::inDistrict($this->district)->orderBy('name')->get(['id', 'name', 'live_at', 'is_demo'])
            ->map(fn (Merchant $m) => [$m->name, collect([$m->live_at, $few && ! $m->is_demo ? null : $first->get($m->id)])->filter()->min()])
            ->filter(fn (array $m) => $m[1] !== null && $m[1]->gte($period->start) && $m[1]->lt($period->end()))->sortBy(fn (array $m) => $m[1]->timestamp);

        return Report::section('New shops', 'table', $new->map(fn (array $m) => Report::line($m[0], Report::TEXT, 'Since '.$m[1]->copy()->setTimezone(config('fraud.timezone'))->format('F j, Y')))->all(),
            $new->isEmpty() ? "No new shops this {$period->unit()}." : 'Shops that started taking credits, by the day they went live or first had a sale.');
    }
}
