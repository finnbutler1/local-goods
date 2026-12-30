<?php

namespace App\Services\Reports;

use App\Models\Employer;
use App\Services\Sandbox\Sandbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which of its people's payments an employer's figures may count, and up to
 * when (ADR 0060). Everything an employer reads that depends on spending
 * comes from here: totals, people, waiting payments, what is still with
 * employees, pages, reports and CSVs. So nothing can be subtracted to find
 * one payment.
 *
 * This month updates at most once a day, at midnight in DC, and only when at
 * least 5 different people have spent since the last update. The page is one
 * update behind: an update shows once 5 more people have spent after it.
 * Without that, the month's final total less the last update would be its
 * last few payments, perhaps one person's.
 *
 * A finished month opens on the 5th, complete, if at least 5 people spent in
 * it. With fewer it never shows, and a quarter leaves it out and says so.
 *
 * Inside a sandbox everything shows right away: its people are fictional. A
 * residential building there skips only the waiting (for the daily update, and
 * for the 5th: no late Stripe message can arrive) and keeps the 5-person rule,
 * so a landlord trying it sees the rule work (ADR 0062).
 */
final class EmployerSpending
{
    /** A month is finished for reading on this day of the next one: a late Stripe message can still date a line back. */
    public const OPENS_ON_DAY = 5;

    public readonly bool $instant;

    /** A sandbox's building: right away, but never fewer than 5 people. */
    private readonly bool $keepsGroups;

    /** The day of the next month a month is finished for reading. */
    public readonly int $opensOnDay;

    private readonly Carbon $now;

    private Measures $measures;

    private ?Collection $all = null;

    /** @var array<string, array{rows: Collection, through: ?Carbon, updated: ?Carbon, complete: bool}> */
    private array $months = [];

    /** @param  Collection|null  $rows  its Measures::spending() rows up to now, when the caller has them (DistrictSpending) */
    public function __construct(Employer|int $employer, ?Carbon $now = null, private ?Collection $rows = null)
    {
        $this->now = ($now ?? now())->copy()->setTimezone(config('fraud.timezone'));
        $this->instant = Sandbox::active();
        $this->keepsGroups = $this->instant && ($employer instanceof Employer ? $employer : Employer::find($employer))?->isBuilding();
        $this->opensOnDay = $this->keepsGroups ? 1 : self::OPENS_ON_DAY;
        $this->measures = Measures::employer($employer);
    }

    public function now(): Carbon
    {
        return $this->now->copy();
    }

    /** Whether the month containing $at is finished and open, complete. */
    public function isOpen(Carbon $at): bool
    {
        return $this->now->gte(self::opensOn($at)->day($this->opensOnDay));
    }

    /** The day the month containing $at opens, complete. */
    public static function opensOn(Carbon $at): Carbon
    {
        return $at->copy()->setTimezone(config('fraud.timezone'))->startOfMonth()->addMonth()->day(self::OPENS_ON_DAY);
    }

    /** The first day of the newest month that is finished and open. */
    public function lastOpenMonth(): Carbon
    {
        return $this->now->copy()->startOfMonth()->subMonths($this->now->day < $this->opensOnDay ? 2 : 1);
    }

    /**
     * What may be counted of the month containing $at.
     *
     * rows: its payments and refunds, empty when nothing may be shown.
     * through: they count what happened before this moment; null when nothing shows.
     * updated: the day this figure changed last; null when nothing shows or it is complete.
     *
     * @return array{rows: Collection, through: ?Carbon, updated: ?Carbon, complete: bool}
     */
    public function month(Carbon $at): array
    {
        $start = $at->copy()->setTimezone(config('fraud.timezone'))->startOfMonth();

        return $this->months[$start->format('Y-m')] ??= $this->work($start);
    }

    /** Every row counted in the month containing $at, shown or not: only for DistrictSpending. */
    public function everything(Carbon $at): Collection
    {
        return $this->all()->where('month', $at->copy()->setTimezone(config('fraud.timezone'))->format('Y-m'))->values();
    }

    /** Every row of the months before $at's, shown or not: only for counting who had been where before. */
    public function earlier(Carbon $at): Collection
    {
        return $this->all()->filter(fn ($row) => $row->month < $at->copy()->setTimezone(config('fraud.timezone'))->format('Y-m'));
    }

    /** Payments waiting for a person when this month's figures were last worked out; null when they don't show. */
    public function waitingCount(): ?int
    {
        $through = $this->month($this->now)['through'];

        return $through === null ? null : $this->measures->waiting($through)['count'];
    }

    /** People who spent in a week: null for 1 to 4, or when it isn't in an update yet ('later'). @return array{people: ?int, later: bool} */
    public function week(Carbon $monday): array
    {
        $end = $monday->copy()->addWeek();
        $counted = collect();
        $covered = false;
        foreach ([$monday, $end->copy()->subDay()] as $day) {
            $month = $day->copy()->startOfMonth();
            $open = $this->isOpen($month);
            // A finished month's people are counted even when its dollars can't show.
            $rows = $open ? $this->all()->where('month', $month->format('Y-m')) : $this->month($month)['rows'];
            $counted = $counted->concat($rows->filter(fn ($row) => $row->at->gte($monday) && $row->at->lt($end)));
            $covered = $covered || $open || ($this->month($month)['through']?->gt($monday) ?? false);
        }
        $people = SmallGroups::people($counted);

        return ['people' => ! $covered || ($people > 0 && $people < SmallGroups::MINIMUM && (! $this->instant || $this->keepsGroups)) ? null : $people, 'later' => ! $covered];
    }

    /** @return array{rows: Collection, through: ?Carbon, updated: ?Carbon, complete: bool} */
    private function work(Carbon $start): array
    {
        $rows = $this->all()->where('month', $start->format('Y-m'))->values();
        $end = $start->copy()->addMonth();
        $nothing = ['rows' => collect(), 'through' => null, 'updated' => null, 'complete' => false];

        if ($this->instant) {
            if ($this->keepsGroups && ! SmallGroups::enough($rows)) {
                return ['complete' => $this->isOpen($start)] + $nothing;
            }

            return ['rows' => $rows, 'through' => $end->min($this->now->copy()->addSecond()), 'updated' => $this->now->copy(), 'complete' => $this->isOpen($start)];
        }
        if ($this->isOpen($start)) {
            return SmallGroups::enough($rows) ? ['rows' => $rows, 'through' => $end, 'updated' => null, 'complete' => true] : ['complete' => true] + $nothing;
        }

        $updates = self::updates($rows, $this->now->copy()->startOfDay()->min($end));
        if (count($updates) < 2) {
            return $nothing;
        }
        [$through, $updated] = array_slice($updates, -2);

        return ['rows' => $rows->filter(fn ($row) => $row->known->lt($through))->values(), 'through' => $through, 'updated' => $updated, 'complete' => false];
    }

    /**
     * The midnights by which 5 different people had spent since the one before.
     *
     * @return list<Carbon>
     */
    private static function updates(Collection $rows, Carbon $last): array
    {
        $updates = $people = [];
        foreach ($rows->where('refund', false)->groupBy(fn ($row) => $row->known->toDateString())->sortKeys() as $day => $paid) {
            $midnight = Carbon::parse($day, $last->getTimezone())->addDay();
            if ($midnight->gt($last)) {
                break;
            }
            $people += array_flip($paid->pluck('employee_id')->all());
            if (count($people) >= SmallGroups::MINIMUM) {
                $updates[] = $midnight;
                $people = [];
            }
        }

        return $updates;
    }

    /**
     * Every row, with the DC month it is counted in and when we knew of it. A
     * refund can be dated by Stripe some days back; it counts from the day it
     * was written, or an update already read would change by its amount. One
     * that arrives after its month opened counts in the month it arrived.
     */
    private function all(): Collection
    {
        if ($this->all !== null) {
            return $this->all;
        }
        $zone = config('fraud.timezone');

        return $this->all = ($this->rows ?? $this->measures->spending(null, $this->now->copy()->addSecond()))->each(function ($row) use ($zone) {
            $row->known = $row->at->copy()->setTimezone($zone);
            if ($row->refund) {
                $written = DB::table('credit_ledger_entries')->where('id', '<', $row->line_id)->max('created_at');
                $row->known = $written === null ? $row->known : $row->known->max(Carbon::parse($written, 'UTC')->setTimezone($zone));
            }
            $dated = $row->at->copy()->setTimezone($zone);
            $row->month = ($row->known->gte(self::opensOn($dated)) ? $row->known : $dated)->format('Y-m');
        });
    }
}
