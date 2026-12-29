<?php

namespace App\Services\Reports;

use App\Support\Money;
use Illuminate\Support\Carbon;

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

    /** A month or quarter smaller than this gets no percentage change: a few payments would swing it. */
    public const TOO_SMALL_FOR_PERCENT = 10000;

    /**
     * @param  string  $status  one sentence: complete, or how far it goes and why
     * @param  list<array{heading: string, type: 'figures'|'table'|'bars', intro: ?string, lines: list<array{label: string, unit: string, value: int|string|null, note: ?string}>}>  $sections
     */
    public function __construct(
        public readonly string $organization,
        public readonly Period $period,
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

    /** "Complete" or how far it goes, for a report that isn't held back (the BID's and a shop's). */
    public static function liveStatus(Period $period, Carbon $now): string
    {
        return $period->isOpen($now) ? 'Complete.'
            : 'So far, up to '.$now->format('F j, Y, g:i A').' in Washington, DC. Complete from '.$period->opensOn()->format('F j, Y').'.';
    }

    /** @return list<list<string>> */
    public function csvRows(): array
    {
        $period = $this->period->label();
        $rows = [
            [$period, 'About', 'Organization', $this->organization, self::TEXT, ''],
            [$period, 'About', 'Up to date', $this->status, self::TEXT, ''],
            [$period, 'About', 'What this is', $this->honesty, self::TEXT, ''],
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
