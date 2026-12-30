<?php

namespace App\Services\Reports;

use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * One finished impact report (ADR 0060). The page, the printout and the CSV
 * are all made from this, so they always say the same.
 */
final class Report
{
    public const CSV_HEADERS = ['Period', 'Section', 'Figure', 'Value', 'Unit', 'Note'];

    public const MONEY = 'dollars';

    public const COUNT = 'count';

    public const TEXT = 'text';

    /** An unfinished period inside a sandbox. */
    public const INSTANT = 'Updated right away, because this is a demo with fictional people. On the real site spending updates at most once a day, and only after enough people have spent.';

    /** The note under "Other" in a split by kind of shop. */
    public const OTHER = 'At least two kinds of shop together, with too few people to show each alone.';

    /** A month or quarter smaller than this gets no percentage change: a few payments would swing it. */
    public const TOO_SMALL_FOR_PERCENT = 10000;

    /**
     * @param  string  $title  "Employer report", "Building report", "District report" or "Shop report"
     * @param  string  $summary  one sentence with the main figures, first on the report
     * @param  string  $status  "Finished quarter.", or how far it goes and why
     * @param  list<array{heading: string, type: 'figures'|'table'|'bars', intro: ?string, lines: list<array{label: string, unit: string, value: int|string|null, note: ?string}>}>  $sections
     */
    public function __construct(
        public readonly string $title,
        public readonly string $organization,
        public readonly Period $period,
        public readonly string $summary,
        public readonly string $status,
        public readonly string $honesty,
        public readonly array $sections,
    ) {}

    /** @return array{label: string, unit: string, value: int|string|null, note: ?string} */
    public static function line(string $label, string $unit, int|string|null $value, ?string $note = null): array
    {
        return compact('label', 'unit', 'value', 'note');
    }

    /** @return array{heading: string, type: string, intro: ?string, lines: list<array<string, mixed>>} */
    public static function section(string $heading, string $type, array $lines, ?string $intro = null): array
    {
        return ['heading' => $heading, 'type' => $type, 'intro' => $intro, 'lines' => array_values(array_filter($lines))];
    }

    /** What a page shows for a line's value. */
    public static function show(array $line): string
    {
        return match (true) {
            $line['value'] === null => 'Not shown',
            $line['unit'] === self::MONEY => Money::format((int) $line['value']),
            $line['unit'] === self::COUNT => number_format((int) $line['value']),
            default => (string) $line['value'],
        };
    }

    /**
     * The change from the period before, in words. No percentage from nothing
     * or from a very small period.
     */
    public static function change(int $now, int $before, int $peopleBefore): string
    {
        $difference = $now - $before;
        $words = $difference === 0 ? 'No change' : ($difference > 0 ? 'Up ' : 'Down ').Money::format(abs($difference));

        return $difference !== 0 && $before >= self::TOO_SMALL_FOR_PERCENT && $peopleBefore >= SmallGroups::MINIMUM
            ? $words.' ('.round(100 * abs($difference) / $before).'%)' : $words;
    }

    /** "Finished month." or "Finished quarter." */
    public static function finished(Period $period): string
    {
        return "Finished {$period->unit()}.";
    }

    /** $4,680 for a whole amount, $4,680.25 for any other. */
    public static function dollars(int $cents): string
    {
        return str(Money::format($cents))->replaceEnd('.00', '')->toString();
    }

    /** "8 independent shops": the count and its word. */
    public static function counted(int $count, string $word): string
    {
        return number_format($count).' '.Str::plural($word, $count);
    }

    /**
     * The first sentence of an employer's or the district's report.
     *
     * @param  Collection  $rows  the payments that may be shown
     * @param  list<string>  $leftOut  finished months with nothing to show
     * @param  string  $person  "employee", or "resident" for a building
     */
    public static function spendingSummary(Collection $rows, bool $finished, array $leftOut, string $person = 'employee'): string
    {
        if ($rows->isEmpty()) {
            return $finished ? 'No spending to show: nobody spent, or fewer than 5 people did.' : 'Not enough people have spent to show it yet.';
        }
        $payments = $rows->where('refund', false);
        $people = self::counted(SmallGroups::people($rows), $person);

        return ($finished ? "{$people} made " : "So far, {$people} made ").self::counted($payments->count(), 'payment')
            .' at '.self::counted($payments->pluck('merchant_id')->unique()->count(), 'independent shop').', spending '.self::dollars((int) $rows->sum('cents'))
            .($rows->contains('refund', true) ? ' after refunds' : '').($leftOut === [] ? '' : ', not counting '.implode(' and ', $leftOut)).'.';
    }

    /** What the "change" section says when there is nothing before this period. */
    public static function nothingEarlier(Period $period): array
    {
        return self::section("Change from the {$period->unit()} before", 'table', [], "No earlier {$period->unit()} to compare yet.");
    }

    /** Finished, or how far it goes, for a report that isn't held back (the BID's and a shop's). */
    public static function liveStatus(Period $period, Carbon $now): string
    {
        return $period->isOpen($now) ? self::finished($period)
            : 'So far, up to '.$now->format('F j, Y, g:i A').' in Washington, DC. Complete from '.$period->opensOn()->format('F j, Y').'.';
    }

    /** @return list<list<string>> */
    public function csvRows(): array
    {
        $period = $this->period->label();
        $rows = [
            [$period, 'About', 'Report', $this->title, self::TEXT, ''],
            [$period, 'About', 'Organization', $this->organization, self::TEXT, ''],
            [$period, 'About', 'What this is', $this->honesty, self::TEXT, ''],
            [$period, 'About', 'Summary', $this->summary, self::TEXT, ''],
            [$period, 'About', 'Status', $this->status, self::TEXT, ''],
        ];
        foreach ($this->sections as $section) {
            foreach ($section['lines'] as $line) {
                $rows[] = [$period, $section['heading'], $line['label'], match (true) {
                    $line['value'] === null => 'Not shown',
                    $line['unit'] === self::MONEY => Money::toDollars((int) $line['value']),
                    default => (string) $line['value'],
                }, $line['unit'], (string) $line['note']];
            }
            if ($section['lines'] === [] && $section['intro'] !== null) {
                $rows[] = [$period, $section['heading'], '', '', self::TEXT, $section['intro']];
            }
        }

        return $rows;
    }
}
