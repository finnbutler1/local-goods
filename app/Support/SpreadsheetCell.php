<?php

namespace App\Support;

/**
 * One cell of a CSV export, safe to open in a spreadsheet (ADR 0050, item 4).
 *
 * A spreadsheet runs a cell starting with = + - @ (or a tab or return) as a
 * formula; a leading ' makes it text. Spaces, a line break or an invisible
 * mark in front, and the wide forms some keyboards type, count too. A plain
 * negative amount ("-4.13", a refund row) is a number, not a formula, so it
 * stays one. Every CSV export writes every cell through here
 * (SpreadsheetCellTest checks).
 */
final class SpreadsheetCell
{
    /** Bytes, not /u: a cell that isn't valid UTF-8 must still be caught. Last: = + - @ in their wide forms. */
    private const RUNS = '/^(?:[\t\r\n]|(?:\s|\xC2\xA0|\xE2\x80\x8B|\xEF\xBB\xBF)*(?:[=+\-@]|\xEF\xBC[\x9D\x8B\x8D\xA0]))/';

    public static function safe(string|int|float|null $value): string
    {
        $value = (string) $value;

        return preg_match(self::RUNS, $value) && ! preg_match('/^-\d+(\.\d+)?$/', $value) ? "'".$value : $value;
    }
}
