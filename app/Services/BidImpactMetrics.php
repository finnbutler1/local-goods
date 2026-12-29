<?php

namespace App\Services;

use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Services\Reports\Measures;
use App\Services\Reports\SmallGroups;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The BID impact page's numbers, from Measures (ADR 0060, before that ADR
 * 0017): cleared payments less shop refunds, each on the day it cleared or
 * completed, in Washington, DC time, the same as EmployerMetrics, so the BID
 * and HR dashboards always agree. Employees are only ever counted, never
 * named. Counts of payments, people and shops are unchanged by a refund.
 *
 * A week or an employer about too few people has no figures (SmallGroups).
 *
 * With a district (ADR 0047 step 2), everything counts only spending at
 * merchants in that district and only its employers, employees and
 * merchants: what that district's BID admin sees. Without one, every
 * district.
 */
class BidImpactMetrics
{
    /**
     * @return array{
     *     month: Carbon, has_activity: bool,
     *     this_month: array{spent_cents: int, visits: int, merchants: int, employees: int, employers: int},
     *     all_time: array{spent_cents: int, visits: int, merchants: int, employees: int, employers: int},
     *     refunded: array{this_month: int, all_time: int},
     *     enrolled: int, employers_total: int, merchants_total: int, held_count: int, held_cents: int,
     *     weeks: list<array{start: Carbon, enough: bool, visits: ?int, cents: ?int, refunded_cents: ?int}>,
     *     employers: list<array{employer: Employer, enrolled: int, figures: ?array{spent_cents: int, visits: int, merchants: int, employees: int, employers: int}}>,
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
            'weeks' => self::weeks($rows, $trendStart),
            'employers' => self::employers($employers()->withCount('employees')->orderBy('id')->get(), $thisMonth),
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

    /**
     * Monday-to-Sunday weeks, oldest first; the last is this week so far. A
     * week about too few people has no figures (SmallGroups), nor has the next
     * smallest where the month's total would give it away.
     *
     * @return list<array{start: Carbon, enough: bool, visits: ?int, cents: ?int, refunded_cents: ?int}>
     */
    private static function weeks(Collection $rows, Carbon $trendStart): array
    {
        $weeks = EmployerMetrics::byWeek($rows, $trendStart);
        $labelled = collect($weeks)->flatMap(fn (Collection $in, string $start) => $in->map(fn ($row) => (object) [...(array) $row, 'week' => $start]));
        $shown = SmallGroups::split($labelled, fn ($row) => $row->week)['shown'];

        return collect($weeks)->map(function (Collection $in, string $start) use ($shown, $trendStart) {
            $enough = $in->isEmpty() || $shown->has($start);

            return [
                'start' => Carbon::parse($start, $trendStart->getTimezone()), 'enough' => $enough,
                'visits' => $enough ? $in->where('refund', false)->count() : null, 'cents' => $enough ? (int) $in->sum('cents') : null,
                'refunded_cents' => $enough ? -(int) $in->where('refund', true)->sum('cents') : null,
            ];
        })->values()->all();
    }

    /**
     * This month by employer. No figures for one with too few people, nor for
     * the next smallest where the district's total would give it away.
     *
     * @param  Collection<int, Employer>  $employers
     * @return list<array{employer: Employer, enrolled: int, figures: ?array<string, int>}>
     */
    private static function employers(Collection $employers, Collection $thisMonth): array
    {
        $shown = SmallGroups::split($thisMonth, fn ($row) => $row->employer_id)['shown'];

        return $employers->map(fn (Employer $employer) => [
            'employer' => $employer, 'enrolled' => (int) $employer->employees_count,
            'figures' => $shown->has($employer->id) ? self::summarise($shown[$employer->id]) : null,
        ])->values()->all();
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
