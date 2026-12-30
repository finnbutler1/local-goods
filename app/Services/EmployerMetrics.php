<?php

namespace App\Services;

use App\Models\Employer;
use App\Models\Merchant;
use App\Services\Reports\EmployerSpending;
use App\Services\Reports\SmallGroups;
use App\Support\MerchantGroups;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the employer page may show about its people's spending (ADR 0060):
 * cleared payments less shop refunds, each on the day it cleared or
 * completed, in Washington, DC time.
 *
 * EmployerSpending decides which payments may be counted yet. A figure that
 * may not show is null and never leaves this class.
 */
class EmployerMetrics
{
    public const TREND_WEEKS = 8;

    /**
     * @return array{
     *     month: Carbon, enrolled: int, given_people: int, staff: ?int, participating: int, instant: bool, updated: ?Carbon, through: ?Carbon,
     *     enough: bool, held_count: ?int, redeemers: ?int, participation_pct: ?int, staff_pct: ?int, visits: ?int, businesses: ?int,
     *     first_visits: ?int, spent_cents: ?int, refunded: bool,
     *     categories_month: Carbon, categories: list<array{label: string, cents: int}>,
     *     weeks: list<array{start: Carbon, people: ?int, later: bool}>
     * }
     */
    public function for(Employer $employer, ?Carbon $now = null): array
    {
        $spending = new EmployerSpending($employer, $now);
        $now = $spending->now();
        ['rows' => $month, 'through' => $through, 'updated' => $updated] = $spending->month($now);
        $enough = $through !== null && $month->isNotEmpty();
        $people = SmallGroups::people($month);
        $payments = $month->where('refund', false);
        $only = fn (callable $figure) => $enough ? $figure() : null;
        // As in the report (EmployerReport): of people ever given credits, so marking someone as left changes no share (ADR 0061).
        $given = DB::table('credit_allocations')->where('employer_id', $employer->id)->where('allocated_at', '<=', $now->copy()->utc())->distinct()->count('employee_id');
        $finished = $spending->lastOpenMonth();

        return [
            'month' => $now->copy()->startOfMonth(),
            'enrolled' => $employer->employees()->whereNull('left_at')->count(),
            'given_people' => $given,
            'staff' => $employer->staff_count,
            // Taking sales now in the employer's district (ADR 0047 step 2); none without a district.
            'participating' => $employer->district_id === null ? 0
                : Merchant::inDistrict($employer->district_id)->takingSales()->count(),
            'instant' => $spending->instant,
            'updated' => $updated,
            'through' => $through,
            'enough' => $enough,
            // How many waited at the last update, never the amount: it could be one person's.
            'held_count' => $only($spending->waitingCount(...)),
            'redeemers' => $only(fn () => $people),
            'participation_pct' => $only(fn () => $given === 0 ? 0 : (int) round(100 * $people / $given)),
            'staff_pct' => $only(fn () => $employer->staff_count ? (int) round(100 * $people / $employer->staff_count) : null),
            'visits' => $only(fn () => $payments->count()),
            'businesses' => $only(fn () => $payments->pluck('merchant_id')->unique()->count()),
            'first_visits' => $only(fn () => self::firstVisits($payments, $spending->earlier($now), $spending->instant)),
            'spent_cents' => $only(fn () => (int) $month->sum('cents')),
            'refunded' => $enough && $month->contains('refund', true),
            'categories_month' => $finished,
            'categories' => self::categories([$spending->month($finished)['rows']]),
            'weeks' => collect(range(0, self::TREND_WEEKS - 1))->map(fn (int $i) => self::trendStart($now)->addWeeks($i))
                ->map(fn (Carbon $monday) => ['start' => $monday] + $spending->week($monday))->all(),
        ];
    }

    /** Monday of the oldest week in the trend, DC time. */
    public static function trendStart(Carbon $now): Carbon
    {
        return $now->copy()->setTimezone(config('fraud.timezone'))->startOfWeek(Carbon::MONDAY)->subWeeks(self::TREND_WEEKS - 1);
    }

    /** @return array<string, Collection> Monday-to-Sunday weeks, oldest first, by first day; the last is this week so far. */
    public static function byWeek(Collection $rows, Carbon $trendStart): array
    {
        $byWeek = $rows->groupBy(fn ($row) => $row->at->copy()->setTimezone(config('fraud.timezone'))->startOfWeek(Carbon::MONDAY)->toDateString());

        return collect(range(0, self::TREND_WEEKS - 1))->map(fn (int $i) => $trendStart->copy()->addWeeks($i)->toDateString())
            ->mapWithKeys(fn (string $start) => [$start => $byWeek->get($start, collect())])->all();
    }

    /** How many times an employee paid at a business where they never had a cleared payment before; null for 1 to 4. */
    public static function firstVisits(Collection $payments, Collection $earlier, bool $instant = false): ?int
    {
        $pair = fn ($row) => $row->employee_id.'-'.$row->merchant_id;
        $before = $earlier->where('refund', false)->map($pair)->flip();
        $first = $payments->map($pair)->unique()->reject(fn (string $p) => $before->has($p))->count();

        return $first > 0 && $first < SmallGroups::MINIMUM && ! $instant ? null : $first;
    }

    /**
     * The four display groups, highest first, then "Other" for what is too
     * small to show, always at least two kinds of shop. Empty when there are
     * too few people to split at all.
     *
     * Takes the payments in parts that are also shown on their own somewhere
     * (each month of a quarter, each employer of a district). A kind one part
     * had to hide stays in Other, or the parts would give it away.
     *
     * @param  iterable<Collection>  $parts
     * @return list<array{label: string, cents: int}>
     */
    public static function categories(iterable $parts): array
    {
        $group = fn ($row) => MerchantGroups::groupOf((string) $row->category);
        $rows = $hidden = collect();
        foreach ($parts as $part) {
            $hidden = $hidden->concat(SmallGroups::split($part, $group, 2)['other']->map($group));
            $rows = $rows->concat($part);
        }
        [$other, $shown] = $rows->groupBy($group)->partition(fn (Collection $in, string $kind) => $hidden->contains($kind));
        $shown = $shown->sortByDesc(fn (Collection $in) => (int) $in->sum('cents'));
        while ($other->isNotEmpty() && $shown->isNotEmpty() && $other->filter(fn (Collection $in) => $in->contains('refund', false))->count() < 2) {
            $smallest = $shown->keys()->last();
            $other[$smallest] = $shown->pull($smallest);
        }

        return $shown->map(fn (Collection $in, string $kind) => ['label' => MerchantGroups::label($kind), 'cents' => (int) $in->sum('cents')])->values()
            ->when($shown->isNotEmpty() && $other->isNotEmpty(), fn ($list) => $list->push(['label' => 'Other', 'cents' => (int) $other->flatten(1)->sum('cents')]))->all();
    }
}
