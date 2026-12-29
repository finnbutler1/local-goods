<?php

namespace App\Services;

use App\Models\Employer;
use App\Models\Merchant;
use App\Services\Reports\Measures;
use App\Services\Reports\SmallGroups;
use App\Support\MerchantGroups;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What an employer may see about its people's spending, from Measures
 * (ADR 0060): cleared payments less shop refunds, each on the day it cleared
 * or completed, in Washington, DC time.
 *
 * The minimum group is applied here, not on the page: a figure that is about
 * fewer than 5 people is null, and never leaves this class. Categories are
 * only for a finished month, and weeks have people but never dollars, so
 * two of them can't be subtracted to find one person's spending.
 */
class EmployerMetrics
{
    public const TREND_WEEKS = 8;

    /** A month is finished for reading on this day of the next one: a late Stripe message can still date a line back. */
    public const OPENS_ON_DAY = 5;

    /**
     * @return array{
     *     month: Carbon, enrolled: int, staff: ?int, participating: int, held_count: int, enough: bool,
     *     redeemers: ?int, participation_pct: ?int, staff_pct: ?int, visits: ?int, businesses: ?int, first_visits: ?int, spent_cents: ?int, refunded: bool,
     *     categories_month: Carbon, categories: list<array{label: string, cents: int}>,
     *     weeks: list<array{start: Carbon, people: ?int}>
     * }
     */
    public function for(Employer $employer, ?Carbon $now = null): array
    {
        $measures = Measures::employer($employer);
        $before = $now?->copy()->addSecond();
        $now = ($now ?? now())->copy()->setTimezone(config('fraud.timezone'));
        [$monthStart] = EmployerProgram::month($now);
        $trendStart = self::trendStart($now);
        $finished = self::lastFinishedMonth($now);

        $recent = $measures->spending($monthStart->copy()->min($trendStart->copy()->utc()), $before);
        $month = $recent->filter(fn ($row) => $row->at->gte($monthStart))->values();
        $payments = $month->where('refund', false);
        $enough = SmallGroups::enough($month);
        $people = SmallGroups::people($month);
        $only = fn (callable $figure) => $enough ? $figure() : null;

        $enrolled = $employer->employees()->count();

        return [
            'month' => $now->copy()->startOfMonth(),
            'enrolled' => $enrolled,
            'staff' => $employer->staff_count,
            // Taking sales now in the employer's district (ADR 0047 step 2); none without a district.
            'participating' => $employer->district_id === null ? 0
                : Merchant::inDistrict($employer->district_id)->takingSales()->count(),
            // How many wait, never the amount: it could be one person's.
            'held_count' => $measures->waiting()['count'],
            'enough' => $enough,
            'redeemers' => $only(fn () => $people),
            'participation_pct' => $only(fn () => $enrolled === 0 ? 0 : (int) round(100 * $people / $enrolled)),
            'staff_pct' => $only(fn () => $employer->staff_count ? (int) round(100 * $people / $employer->staff_count) : null),
            'visits' => $only(fn () => $payments->count()),
            'businesses' => $only(fn () => $payments->pluck('merchant_id')->unique()->count()),
            'first_visits' => $only(fn () => self::firstVisits($payments, $measures->spending(null, $monthStart))),
            'spent_cents' => $only(fn () => (int) $month->sum('cents')),
            'refunded' => $enough && $month->contains('refund', true),
            'categories_month' => $finished,
            'categories' => self::categories($measures->spending(...EmployerProgram::month($finished))),
            'weeks' => self::weeks($recent, $trendStart),
        ];
    }

    /** Monday of the oldest week in the trend, DC time. */
    public static function trendStart(Carbon $now): Carbon
    {
        return $now->copy()->setTimezone(config('fraud.timezone'))->startOfWeek(Carbon::MONDAY)->subWeeks(self::TREND_WEEKS - 1);
    }

    /** The first day of the newest month that is finished and open for reading, DC time. */
    public static function lastFinishedMonth(Carbon $now): Carbon
    {
        $now = $now->copy()->setTimezone(config('fraud.timezone'));

        return $now->copy()->startOfMonth()->subMonths($now->day < self::OPENS_ON_DAY ? 2 : 1);
    }

    /** @return array<string, Collection> Monday-to-Sunday weeks, oldest first, by first day; the last is this week so far. */
    public static function byWeek(Collection $rows, Carbon $trendStart): array
    {
        $byWeek = $rows->groupBy(fn ($row) => $row->at->copy()->setTimezone(config('fraud.timezone'))->startOfWeek(Carbon::MONDAY)->toDateString());

        return collect(range(0, self::TREND_WEEKS - 1))->map(fn (int $i) => $trendStart->copy()->addWeeks($i)->toDateString())
            ->mapWithKeys(fn (string $start) => [$start => $byWeek->get($start, collect())])->all();
    }

    /** How many times an employee paid at a business where they never had a cleared payment before; null for 1 to 4. */
    private static function firstVisits(Collection $payments, Collection $earlier): ?int
    {
        $pair = fn ($row) => $row->employee_id.'-'.$row->merchant_id;
        $before = $earlier->where('refund', false)->map($pair)->flip();
        $first = $payments->map($pair)->unique()->reject(fn (string $p) => $before->has($p))->count();

        return $first > 0 && $first < SmallGroups::MINIMUM ? null : $first;
    }

    /**
     * The four display groups, highest first, then "Other" for what is too
     * small to show. Empty when there are too few people to split at all.
     *
     * @return list<array{label: string, cents: int}>
     */
    private static function categories(Collection $rows): array
    {
        ['shown' => $shown, 'other' => $other] = SmallGroups::split($rows, fn ($row) => MerchantGroups::groupOf((string) $row->category));

        return $shown->map(fn (Collection $in, string $group) => ['label' => MerchantGroups::label($group), 'cents' => (int) $in->sum('cents')])->values()
            ->when($shown->isNotEmpty() && $other->isNotEmpty(), fn ($list) => $list->push(['label' => 'Other', 'cents' => (int) $other->sum('cents')]))->all();
    }

    /** @return list<array{start: Carbon, people: ?int}> people is null for 1 to 4 */
    private static function weeks(Collection $rows, Carbon $trendStart): array
    {
        return collect(self::byWeek($rows, $trendStart))->map(function (Collection $week, string $start) use ($trendStart) {
            $people = SmallGroups::people($week);

            return ['start' => Carbon::parse($start, $trendStart->getTimezone()), 'people' => $people > 0 && $people < SmallGroups::MINIMUM ? null : $people];
        })->values()->all();
    }
}
