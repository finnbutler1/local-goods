<?php

namespace App\Services\Buildings;

use App\Models\Employer;
use App\Services\EmployerMetrics;
use App\Services\Reports\EmployerReport;
use App\Services\Reports\Period;
use App\Services\Reports\Report;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * One manager's buildings side by side, with a combined total (ADR 0062).
 * Every figure is one that building's own report shows for the same period,
 * and the total only adds those up: what a report hides is never in it, and
 * the page says which building was left out. So the total can't be used to
 * work out what a small building's report wouldn't say.
 */
final class AllBuildings
{
    /** key => [label, unit, whether a report may hide it, what it means] */
    public const FIGURES = [
        'bought' => ['Credits bought', Report::MONEY, false, null],
        'given' => ['Given to residents', Report::MONEY, false, null],
        'spent' => ['Spent through Local Goods', Report::MONEY, true, 'Payments that cleared, less refunds by shops.'],
        'paid' => ['Paid to shops', Report::MONEY, true, 'Finished months only, as it stood on the 5th of the next month.'],
        'spenders' => ['Residents who spent', Report::COUNT, true, null],
        'share' => ['Share of residents given credits', Report::TEXT, true, 'The total counts only the buildings whose spending shows.'],
        'remaining' => ['Still with residents, or not shown yet', Report::MONEY, false, 'At the end of the period, or now.'],
        'not_given' => ['Left to give', Report::MONEY, false, 'At the end of the period, or now.'],
    ];

    /** @var Collection<int, array{building: Employer, report: EmployerReport}> */
    private Collection $reports;

    /** @param  Collection<int, Employer>  $buildings */
    public function __construct(Collection $buildings, private ?Carbon $now = null)
    {
        $this->reports = $buildings->map(fn (Employer $b) => ['building' => $b, 'report' => new EmployerReport($b, showFees: false, now: $now)])->values();
    }

    /** @return list<Period> from the first month any of them bought credits */
    public function choices(): array
    {
        return $this->reports->map(fn (array $r) => $r['report']->choices())->sortByDesc(fn (array $choices) => count($choices))->first() ?? [];
    }

    /**
     * @return array{buildings: list<array{name: string, values: array<string, int|string|null>}>, total: array<string, int|string|null>, left_out: list<string>, paid_left_out: list<string>, kinds: list<array{label: string, cents: int}>}
     */
    public function for(Period $period): array
    {
        $each = $this->reports->map(fn (array $r) => ['name' => $r['building']->name] + $r['report']->figures($period));
        $shown = $each->whereNotNull('spent');
        $share = fn (int $spenders, int $given) => $given > 0 ? round(100 * $spenders / $given).'% ('.number_format($spenders).' of '.number_format($given).')' : null;
        $sum = fn (string $figure) => $each->whereNotNull($figure)->isEmpty() ? null : (int) $each->sum($figure);

        return [
            'buildings' => $each->map(fn (array $b) => ['name' => $b['name'], 'values' => ['share' => $b['spenders'] === null ? null : $share($b['spenders'], $b['given_people'])] + $b])->all(),
            'total' => ['share' => $shown->isEmpty() ? null : $share((int) $shown->sum('spenders'), (int) $shown->sum('given_people'))]
                + array_combine($keys = array_diff(array_keys(self::FIGURES), ['share']), array_map($sum, $keys)),
            // A whole building, or some months of a quarter.
            'left_out' => $each->flatMap(fn (array $b) => $b['spent'] === null ? [$b['name']] : array_map(fn (string $month) => "{$b['name']} in {$month}", $b['left_out']))->values()->all(),
            'paid_left_out' => $period->isOpen($this->clock()) ? $shown->whereNull('paid')->pluck('name')->values()->all() : [],
            'kinds' => EmployerMetrics::categories($each->flatMap(fn (array $b) => $b['parts'])->all()),
        ];
    }

    public function clock(): Carbon
    {
        return ($this->now ?? now())->copy()->setTimezone(config('fraud.timezone'));
    }

    /** What a page or file shows for one figure. */
    public static function show(string $figure, int|string|null $value): string
    {
        return Report::show(Report::line('', self::FIGURES[$figure][1], $value));
    }
}
