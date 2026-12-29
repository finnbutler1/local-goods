<?php

namespace App\Services;

use App\Models\Employer;
use App\Models\Merchant;
use App\Services\Reports\Measures;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The employer dashboard's numbers, from Measures (ADR 0060): only cleared
 * payments, less shop refunds, each on the day it cleared or completed, in
 * Washington, DC time. "This month" is the calendar month so far. What waits
 * for a person is everything that waits, however old. A refund never changes
 * the counts of payments and people: the payment happened.
 */
class EmployerMetrics
{
    public const TREND_WEEKS = 8;

    /**
     * @return array{
     *     enrolled: int, staff: ?int, redeemers: int, participation_pct: int, staff_pct: ?int, visits: int, businesses: int, participating: int,
     *     first_visits: int, spent_cents: int, refunded_cents: int, refunded_by_category: array<string, int>, held_count: int, held_cents: int,
     *     categories: list<array{category: string, cents: int, visits: int}>,
     *     weeks: list<array{start: Carbon, visits: int, cents: int, refunded_cents: int}>, month: Carbon
     * }
     */
    public function for(Employer $employer, ?Carbon $now = null): array
    {
        $measures = Measures::employer($employer);
        $before = $now?->copy()->addSecond();
        $now = ($now ?? now())->copy()->setTimezone(config('fraud.timezone'));
        [$monthStart] = EmployerProgram::month($now);
        $trendStart = self::trendStart($now);

        $recent = $measures->spending($monthStart->copy()->min($trendStart->copy()->utc()), $before);
        $thisMonth = $recent->filter(fn ($row) => $row->at->gte($monthStart))->values();
        [$refunds, $payments] = $thisMonth->partition('refund');
        $waiting = $measures->waiting();

        $enrolled = $employer->employees()->count();
        $redeemers = $payments->pluck('employee_id')->unique()->count();

        return [
            'month' => $now->copy()->startOfMonth(),
            'enrolled' => $enrolled,
            'staff' => $employer->staff_count,
            'redeemers' => $redeemers,
            'participation_pct' => $enrolled === 0 ? 0 : (int) round(100 * $redeemers / $enrolled),
            'staff_pct' => $employer->staff_count ? (int) round(100 * $redeemers / $employer->staff_count) : null,
            'visits' => $payments->count(),
            'businesses' => $payments->pluck('merchant_id')->unique()->count(),
            // Taking sales now in the employer's district (ADR 0047 step 2); none without a district.
            'participating' => $employer->district_id === null ? 0
                : Merchant::inDistrict($employer->district_id)->takingSales()->count(),
            'first_visits' => self::firstVisits($payments, $measures->spending(null, $monthStart)),
            'spent_cents' => (int) $thisMonth->sum('cents'),
            'refunded_cents' => -(int) $refunds->sum('cents'),
            'refunded_by_category' => $refunds->groupBy('category')->map(fn ($rows) => -(int) $rows->sum('cents'))->all(),
            'held_count' => $waiting['count'],
            'held_cents' => $waiting['cents'],
            'categories' => self::categories($thisMonth),
            'weeks' => self::weeks($recent, $trendStart),
        ];
    }

    /** Monday of the oldest week in the trend, DC time. */
    public static function trendStart(Carbon $now): Carbon
    {
        return $now->copy()->setTimezone(config('fraud.timezone'))->startOfWeek(Carbon::MONDAY)->subWeeks(self::TREND_WEEKS - 1);
    }

    /** How many times this month an employee paid at a business where they never had a cleared payment before. */
    private static function firstVisits(Collection $payments, Collection $earlier): int
    {
        $pair = fn ($row) => $row->employee_id.'-'.$row->merchant_id;
        $before = $earlier->where('refund', false)->map($pair)->flip();

        return $payments->map($pair)->unique()->reject(fn (string $p) => $before->has($p))->count();
    }

    /** @return list<array{category: string, cents: int, visits: int}> Highest spend first, less this month's refunds. */
    private static function categories(Collection $rows): array
    {
        return $rows->groupBy('category')
            ->map(fn (Collection $in, string $category) => ['category' => $category, 'cents' => (int) $in->sum('cents'), 'visits' => $in->where('refund', false)->count()])
            ->sortByDesc('cents')->values()->all();
    }

    /**
     * Monday-to-Sunday weeks, oldest first; the last is this week so far.
     * cents is less the refunds completed that week.
     *
     * @return list<array{start: Carbon, visits: int, cents: int, refunded_cents: int}>
     */
    public static function weeks(Collection $rows, Carbon $trendStart): array
    {
        $byWeek = $rows->groupBy(fn ($row) => $row->at->copy()->setTimezone(config('fraud.timezone'))->startOfWeek(Carbon::MONDAY)->toDateString());

        return collect(range(0, self::TREND_WEEKS - 1))->map(function (int $i) use ($trendStart, $byWeek) {
            $start = $trendStart->copy()->addWeeks($i);
            $week = $byWeek->get($start->toDateString(), collect());

            return ['start' => $start, 'visits' => $week->where('refund', false)->count(), 'cents' => (int) $week->sum('cents'), 'refunded_cents' => -(int) $week->where('refund', true)->sum('cents')];
        })->all();
    }
}
