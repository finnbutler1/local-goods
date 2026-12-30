<?php

namespace App\Http\Controllers\Concerns;

use App\Services\Reports\Period;
use App\Services\Reports\Report;
use App\Support\SpreadsheetCell;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** One impact report as a page or a CSV (ADR 0060), both from the same Report. */
trait SendsReports
{
    /** @param list<Period> $choices */
    private function page(Report $report, array $choices, string $route, string $lede, array $more = [])
    {
        return view('reports.show', compact('report', 'choices', 'route', 'lede') + $more + ['context' => null]);
    }

    private function file(Report $report): StreamedResponse
    {
        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            foreach ([Report::CSV_HEADERS, ...$report->csvRows()] as $row) {
                fputcsv($out, array_map(SpreadsheetCell::safe(...), $row), escape: '');
            }
            fclose($out);
        }, Str::slug($report->organization.' '.$report->title).'-'.$report->period->key.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
