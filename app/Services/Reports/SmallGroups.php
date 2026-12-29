<?php

namespace App\Services\Reports;

use Illuminate\Support\Collection;

/**
 * The minimum group (ADR 0060): a figure about spending is shown only when at
 * least 5 people are in it and nobody is more than half of it, so no one can
 * read what one person spent. Takes the rows of Measures::spending().
 */
final class SmallGroups
{
    public const MINIMUM = 5;

    public const FEWER = 'Fewer than 5';

    /** People with at least one cleared payment; a refund alone doesn't count someone. */
    public static function people(Collection $rows): int
    {
        return $rows->where('refund', false)->pluck('employee_id')->unique()->count();
    }

    /** Enough people for a total. */
    public static function enough(Collection $rows): bool
    {
        return self::people($rows) >= self::MINIMUM;
    }

    /** Enough people for a part of a total, and nobody over half of it. */
    public static function safePart(Collection $rows): bool
    {
        $byPerson = $rows->groupBy('employee_id')->map(fn (Collection $own) => (int) $own->sum('cents'));

        return self::enough($rows) && 2 * (int) $byPerson->max() <= (int) $byPerson->sum();
    }

    /**
     * Splits a total into parts. The unsafe ones join "other"; while other is
     * itself unsafe, the next smallest part joins it, so taking the shown
     * parts from the total never leaves too few people. If that takes every
     * part, nothing is shown.
     *
     * @param  callable(object): (string|int)  $partOf
     * @return array{shown: Collection<array-key, Collection>, other: Collection}
     */
    public static function split(Collection $rows, callable $partOf): array
    {
        [$shown, $unsafe] = $rows->groupBy($partOf)->partition(self::safePart(...));
        $other = $unsafe->flatten(1);
        $shown = $shown->sortBy(fn (Collection $part) => (int) $part->sum('cents'));

        while ($other->isNotEmpty() && ! self::safePart($other) && $shown->isNotEmpty()) {
            $other = $other->concat($shown->first());
            $shown = $shown->slice(1);
        }

        return ['shown' => $shown->reverse(), 'other' => $other];
    }
}
