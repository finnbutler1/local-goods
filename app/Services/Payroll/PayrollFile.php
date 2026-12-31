<?php

namespace App\Services\Payroll;

use App\Support\SpreadsheetCell;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The payroll file, written whole before any of it is sent (ADR 0065): every
 * gift and correction of the days, however many, or no file at all. Read from
 * one moment, in one transaction that writes nothing. Past 2 MB it waits in a
 * temporary file that PHP deletes, not in memory.
 */
final class PayrollFile
{
    public const NOT_WHOLE = 'The payroll file didn\'t get every row, so it wasn\'t sent.';

    /** @return resource at its start */
    public static function write(PayrollPeriod $period)
    {
        return DB::transaction(function () use ($period) {
            $file = fopen('php://temp/maxmemory:2097152', 'w+');
            $expected = $period->countRows();
            $put = fn (array $row) => fputcsv($file, $row, escape: '') !== false || throw new RuntimeException(self::NOT_WHOLE);
            $put(PayrollPeriod::HEADERS);
            $written = 0;
            foreach ($period->rows() as $row) {
                $put(array_map(SpreadsheetCell::safe(...), $row));
                $written++;
            }
            if ($written !== $expected) {
                throw new RuntimeException(self::NOT_WHOLE);
            }
            rewind($file);

            return $file;
        });
    }
}
