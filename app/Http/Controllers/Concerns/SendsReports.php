<?php

namespace App\Http\Controllers\Concerns;

use App\Services\Reports\Period;
use App\Services\Reports\Report;
use App\Support\HonestyLabels;
use App\Support\SpreadsheetCell;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** One impact report as a page or a CSV (ADR 0060), both from the same Report. */
trait SendsReports
{
    /** Every report says what its people and money are, on paper and in the file too. */
    private function honesty(bool $demo): string
    {
        return $demo
            ? 'Demo data. All people, businesses and payments are fictional. '.HonestyLabels::moneyMode().': '.HonestyLabels::NO_REAL_MONEY.'.'
            : HonestyLabels::realLine();
    }

    /** @param list<Period> $choices */
    private function page(Report $report, array $choices, string $route, string $lede, array $more = [])
    {
        return view('reports.show', compact('report', 'choices', 'route', 'lede') + $more + ['kicker' => null, 'context' => null]);
    }

    private function file(Report $report): StreamedResponse
    {
        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            foreach ([Report::CSV_HEADERS, ...$report->csvRows()] as $row) {
                fputcsv($out, array_map(SpreadsheetCell::safe(...), $row), escape: '');
            }
            fclose($out);
        }, Str::slug($report->organization).'-report-'.$report->period->key.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
