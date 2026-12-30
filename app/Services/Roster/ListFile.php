<?php

namespace App\Services\Roster;

use InvalidArgumentException;
use Normalizer;

/**
 * Reads an uploaded employee list (ADR 0061): the text of a CSV file, in
 * memory, into rows of name, work email and group. Knows nothing about the
 * employer and saves nothing. A file it can't read for certain is refused
 * whole, with what to do about it: a name is never guessed.
 */
final class ListFile
{
    public const MOST_ROWS = 200;

    public const MOST_BYTES = 256 * 1024;

    /** What HR systems call the three columns we read. Anything else in the file is not read. */
    private const COLUMNS = [
        'name' => ['name', 'full name', 'employee', 'employee name', 'display name'],
        'email' => ['email', 'e-mail', 'email address', 'work email', 'work e-mail', 'work email address'],
        'group' => ['group', 'group name'],
    ];

    public const EMPTY = 'That file is empty.';

    public const TOO_BIG = 'That file is too big. Use at most 200 people and 256 KB a file, with only the columns name, work email and group.';

    public const TOO_MANY_ROWS = 'That file has more than 200 people. Split it into files of 200 or fewer.';

    public const EXCEL = 'That is an Excel or Numbers file. Open it, choose Save As or Export, pick CSV, and upload that file.';

    public const NOT_TEXT = 'That isn\'t a CSV file. Save your list as CSV and try again.';

    public const NOT_UTF8 = 'We can\'t read some letters in that file, so names could come out wrong. In Excel, choose Save As and pick "CSV UTF-8".';

    public const OPEN_QUOTE = 'A quote mark (") in that file is never closed, so some people could be missed. Remove it and try again.';

    public const NO_HEADER = 'The first row must name the columns: name, work email, group. Only name is needed.';

    public const TWO_THE_SAME = 'Two columns in that file mean the same thing. Keep one name, one work email and one group column.';

    public const NO_ROWS = 'That file has column names but no people.';

    /**
     * @return array{rows: list<array{row: int, name: string, email: string, group: string}>, not_read: int}
     *                                                                                                       row: its number in the file, as a spreadsheet shows it; not_read: how many columns were left alone
     *
     * @throws InvalidArgumentException with what is wrong and what to do
     */
    public static function read(string $text): array
    {
        self::mustBeText($text);
        $text = str_replace(["\r\n", "\r"], "\n", preg_replace('/^\xEF\xBB\xBF/', '', $text));

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $text);
        rewind($stream);
        $first = strtok($text, "\n") ?: '';
        // Excel writes ; in countries that use a decimal comma.
        $separator = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';

        $columns = null;
        $rows = [];
        $line = 0;
        while (($cells = fgetcsv($stream, null, $separator, '"', '')) !== false) {
            $line++;
            $cells = array_map(self::clean(...), $cells);
            if (implode('', $cells) === '') {
                continue;
            }
            if ($columns === null) {
                [$columns, $notRead] = self::columns($cells);

                continue;
            }
            if (count($rows) >= self::MOST_ROWS) {
                throw new InvalidArgumentException(self::TOO_MANY_ROWS);
            }
            $cell = fn (string $column) => isset($columns[$column]) ? ($cells[$columns[$column]] ?? '') : '';
            // A row with only things we don't read (a total, a note) is still shown, as a row with no name.
            $rows[] = ['row' => $line, 'name' => $cell('name'), 'email' => $cell('email'), 'group' => $cell('group')];
        }
        fclose($stream);

        if ($columns === null) {
            throw new InvalidArgumentException(self::EMPTY);
        }
        if ($rows === []) {
            throw new InvalidArgumentException(self::NO_ROWS);
        }

        return ['rows' => $rows, 'not_read' => $notRead];
    }

    private static function mustBeText(string $text): void
    {
        $refusal = match (true) {
            trim($text, " \t\r\n\0") === '' => self::EMPTY,
            strlen($text) > self::MOST_BYTES => self::TOO_BIG,
            // .xlsx and .numbers are zip files; .xls is an OLE file.
            str_starts_with($text, "PK\x03\x04"), str_starts_with($text, "\xD0\xCF\x11\xE0") => self::EXCEL,
            // UTF-16, as Excel's "Unicode text" writes it.
            str_starts_with($text, "\xFF\xFE"), str_starts_with($text, "\xFE\xFF") => self::NOT_UTF8,
            str_contains($text, "\0"), str_starts_with($text, '%PDF') => self::NOT_TEXT,
            ! mb_check_encoding($text, 'UTF-8') => self::NOT_UTF8,
            // "JosÃ©": UTF-8 saved as something else and back. A � is a letter that is already lost.
            preg_match('/[\x{C2}\x{C3}][\x{80}-\x{BF}]|\x{E2}\x{20AC}|\x{FFFD}/u', $text) === 1 => self::NOT_UTF8,
            substr_count($text, '"') % 2 === 1 => self::OPEN_QUOTE,
            default => null,
        };
        if ($refusal !== null) {
            throw new InvalidArgumentException($refusal);
        }
    }

    /** One way to write each letter, and no space at the ends (a no-break space counts as a space). */
    private static function clean(?string $cell): string
    {
        $cell = preg_replace('/^[\s\x{A0}]+|[\s\x{A0}]+$/u', '', (string) $cell);

        return class_exists(Normalizer::class) ? (Normalizer::normalize($cell, Normalizer::FORM_C) ?: $cell) : $cell;
    }

    /**
     * @param  list<string>  $header
     * @return array{array<string, int>, int}
     */
    private static function columns(array $header): array
    {
        $found = [];
        $notRead = 0;
        foreach ($header as $i => $title) {
            $title = mb_strtolower(preg_replace('/[\s_]+/u', ' ', $title));
            $column = array_find_key(self::COLUMNS, fn (array $names) => in_array($title, $names, true));
            if ($column === null) {
                $notRead += $title === '' ? 0 : 1;
            } elseif (isset($found[$column])) {
                throw new InvalidArgumentException(self::TWO_THE_SAME);
            } else {
                $found[$column] = $i;
            }
        }
        if (! isset($found['name'])) {
            throw new InvalidArgumentException(self::NO_HEADER);
        }

        return [$found, $notRead];
    }
}
