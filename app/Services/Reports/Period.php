<?php

namespace App\Services\Reports;

use Illuminate\Support\Carbon;

/** A calendar month or quarter a report is about, in Washington, DC time: "2026-11" or "2026-Q4". */
final class Period
{
    /** The furthest back a report's list goes. */
    private const MONTHS_LISTED = 24;

    private function __construct(public readonly string $key, public readonly Carbon $start, public readonly bool $quarter) {}

    public static function month(Carbon $at): self
    {
        $start = $at->copy()->setTimezone(config('fraud.timezone'))->startOfMonth();

        return new self($start->format('Y-m'), $start, false);
    }

    public static function quarter(Carbon $at): self
    {
        $start = $at->copy()->setTimezone(config('fraud.timezone'))->startOfQuarter();

        return new self($start->format('Y').'-Q'.$start->quarter, $start, true);
    }

    /**
     * The periods to choose from, newest first: months, then quarters, from
     * the month of $first to now.
     *
     * @return list<self>
     */
    public static function choices(?Carbon $first, Carbon $now): array
    {
        $oldest = self::month($now)->start->subMonths(self::MONTHS_LISTED - 1)->max(self::month($first ?? $now)->start);
        $months = $quarters = [];
        for ($at = self::month($now)->start->copy(); $at->gte($oldest); $at = $at->copy()->subMonth()) {
            $months[] = self::month($at);
            $quarters[self::quarter($at)->key] ??= self::quarter($at);
        }

        return [...$months, ...array_values($quarters)];
    }

    /** The one asked for, if it is a choice; or else the newest finished month, or this month when there is none. */
    public static function pick(mixed $key, array $choices, Carbon $now): self
    {
        $months = array_filter($choices, fn (self $p) => ! $p->quarter);

        return collect($choices)->first(fn (self $p) => $p->key === $key)
            ?? collect($months)->first(fn (self $p) => $p->isOpen($now))
            ?? $months[0];
    }

    public function end(): Carbon
    {
        return $this->start->copy()->addMonths($this->quarter ? 3 : 1);
    }

    /** @return list<Carbon> the first day of each of its months */
    public function months(): array
    {
        return array_map(fn (int $i) => $this->start->copy()->addMonths($i), range(0, $this->quarter ? 2 : 0));
    }

    public function previous(): self
    {
        $before = $this->start->copy()->subDay();

        return $this->quarter ? self::quarter($before) : self::month($before);
    }

    /** Finished, and past the 5th of the month after it: complete. */
    public function isOpen(Carbon $now): bool
    {
        return $now->gte($this->opensOn());
    }

    public function opensOn(): Carbon
    {
        return EmployerSpending::opensOn($this->end()->subDay());
    }

    public function label(): string
    {
        return $this->quarter
            ? 'Q'.$this->start->quarter.' '.$this->start->year.' ('.$this->start->format('F').' to '.$this->end()->subDay()->format('F').')'
            : $this->start->format('F Y');
    }

    public function unit(): string
    {
        return $this->quarter ? 'quarter' : 'month';
    }
}
