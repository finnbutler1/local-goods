<?php

namespace App\Support;

/**
 * One cell of a CSV export, safe to open in a spreadsheet (ADR 0050, item 4).
 *
 * A spreadsheet runs a cell starting with = + - @ (or a tab or return) as a
 * formula; a leading ' makes it text. A plain negative amount ("-4.13", a
 * refund row) is a number, not a formula, so it stays one. Every CSV export
 * writes every cell through here (SpreadsheetCellTest checks).
 */
final class SpreadsheetCell
{
    public static function safe(string|int|float|null $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) && ! preg_match('/^-\d+(\.\d+)?$/', $value) ? "'".$value : $value;
    }
}
