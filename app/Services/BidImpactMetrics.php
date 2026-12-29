<?php

namespace App\Services;

use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Services\Reports\Measures;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The BID impact page's numbers, from Measures (ADR 0060, before that ADR
 * 0017): cleared payments less shop refunds, each on the day it cleared or
 * completed, in Washington, DC time, the same as EmployerMetrics, so the BID
 * and HR dashboards always agree. Employees are only ever counted, never
 * named. Counts of payments, people and shops are unchanged by a refund.
 *
 * With a district (ADR 0047 step 2), everything counts only spending at
 * merchants in that district and only its employers, employees and
 * merchants: what that district's BID admin sees. Without one, every
 * district.
 */
class BidImpactMetrics
{
    public function __construct(private EmployerMetrics $employerMetrics) {}

    /**
     * @return array{
     *     month: Carbon, has_activity: bool,
     *     this_month: array{spent_cents: int, visits: int, merchants: int, employees: int, employers: int},
     *     all_time: array{spent_cents: int, visits: int, merchants: int, employees: int, employers: int},
     *     refunded: array{this_month: int, all_time: int},
     *     enrolled: int, employers_total: int, merchants_total: int, held_count: int, held_cents: int,
     *     weeks: list<array{start: Carbon, visits: int, cents: int, refunded_cents: int}>,
     *     employers: list<array{employer: Employer, metrics: array<string, mixed>}>,
     *     recirculation_cents: ?int
     * }
     */
    public function for(?Carbon $asOf = null, ?District $district = null): array
    {
        $now = ($asOf ?? now())->copy()->setTimezone(config('fraud.timezone'));
        [$monthStart] = EmployerProgram::month($now);
        $measures = Measures::district($district);

        $before = $asOf?->copy()->addSecond();
        $trendStart = EmployerMetrics::trendStart($now);
        $rows = $measures->spending($monthStart->copy()->min($trendStart->copy()->utc()), $before);
        $thisMonth = $rows->filter(fn ($row) => $row->at->gte($monthStart))->values();
        $allTime = $measures->totals($before);
        $waiting = $measures->waiting();
        $employers = fn () => Employer::query()->when($district, fn ($q) => $q->inDistrict($district));

        return [
            'month' => $now->copy()->startOfMonth(),
            'has_activity' => $allTime['visits'] > 0,
            'this_month' => self::summarise($thisMonth),
            'all_time' => $allTime,
            'refunded' => ['this_month' => -(int) $thisMonth->where('refund', true)->sum('cents'), 'all_time' => $measures->refundedByShopsCents(before: $before)],
            'enrolled' => Employee::query()->when($district, fn ($q) => $q->whereIn('employer_id', $employers()->select('id')))->count(),
            'employers_total' => $employers()->count(),
            // Taking sales now, as on the employer page: not one still setting up, suspended or closed.
            'merchants_total' => Merchant::query()->when($district, fn ($q) => $q->inDistrict($district))->takingSales()->count(),
            'held_count' => $waiting['count'],
            'held_cents' => $waiting['cents'],
            'weeks' => EmployerMetrics::weeks($rows, $trendStart),
            'employers' => $employers()->orderBy('id')->get()
                ->map(fn (Employer $employer) => ['employer' => $employer, 'metrics' => $this->employerMetrics->for($employer, $asOf)])
                ->all(),
            'recirculation_cents' => $allTime['spent_cents'] > 0 ? self::recirculationCents($allTime['spent_cents']) : null,
        ];
    }

    /**
     * Since launch: what the landing page shows (Measures::demoWorld(), so a
     * real organization's figures never appear under its "Demo data" label,
     * ADR 0047 step 8), or a district's.
     *
     * @return array{spent_cents: int, visits: int, merchants: int, employees: int, employers: int}
     */
    public function totals(?Measures $measures = null): array
    {
        return ($measures ?? Measures::district())->totals();
    }

    /** "If the national study's rate held here": an outside study's rate, never measured by Local Goods. */
    public static function recirculationCents(int $spentCents): int
    {
        return (int) round($spentCents * config('impact.recirculation.independent_rate'));
    }

    /** @return array{spent_cents: int, visits: int, merchants: int, employees: int, employers: int} */
    private static function summarise(Collection $rows): array
    {
        $payments = $rows->where('refund', false);

        return [
            'spent_cents' => (int) $rows->sum('cents'),
            'visits' => $payments->count(),
            'merchants' => $payments->pluck('merchant_id')->unique()->count(),
            'employees' => $payments->pluck('employee_id')->unique()->count(),
            'employers' => $payments->pluck('employer_id')->unique()->count(),
        ];
    }
}
