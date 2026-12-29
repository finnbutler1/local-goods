<?php

namespace App\Http\Controllers\BidAdmin;

use App\Http\Controllers\Controller;
use App\Services\BidImpactMetrics;
use App\Support\CurrentOrganization;
use App\Support\Money;
use App\Support\SpreadsheetCell;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The district's aggregate data as a CSV (ADR 0031), so the partnership's
 * data terms are true: the BID can export it at any time. The same
 * numbers as /bid-admin/impact, counted from the ledger and net of
 * refunds. Counts and totals only: no employee, employer or merchant is
 * named, and no Local Goods fee or revenue is in it.
 */
class ImpactExportController extends Controller
{
    public const HEADERS = ['Period', 'Cleared payments', 'Spent at merchants, net of refunds', 'Refunded by shops', 'Merchants reached', 'Employees who spent', 'Employers whose staff spent'];

    public function __invoke(BidImpactMetrics $metrics, CurrentOrganization $current): StreamedResponse
    {
        // The page's district only, and the file is named after it (ADR 0047 step 2).
        $district = $current->pageDistrict();
        $m = $metrics->for(null, $district);
        $tz = config('fraud.timezone');
        $rows = [
            ['Since launch', $m['all_time']['visits'], Money::toDollars($m['all_time']['spent_cents']), Money::toDollars($m['refunded']['all_time']),
                $m['all_time']['merchants'], $m['all_time']['employees'], $m['all_time']['employers']],
            [$m['month']->format('F Y').' (this month)', $m['this_month']['visits'], Money::toDollars($m['this_month']['spent_cents']), Money::toDollars($m['refunded']['this_month']),
                $m['this_month']['merchants'], $m['this_month']['employees'], $m['this_month']['employers']],
        ];
        foreach ($m['weeks'] as $week) {
            $rows[] = ['Week of '.$week['start']->copy()->setTimezone($tz)->format('Y-m-d'), $week['visits'], Money::toDollars($week['cents']), Money::toDollars($week['refunded_cents']), '', '', ''];
        }

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, self::HEADERS, escape: '');
            foreach ($rows as $row) {
                fputcsv($out, array_map(SpreadsheetCell::safe(...), $row), escape: '');
            }
            fclose($out);
        }, $district->slug.'-impact-'.now()->setTimezone($tz)->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
