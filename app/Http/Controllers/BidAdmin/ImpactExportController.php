<?php

namespace App\Http\Controllers\BidAdmin;

use App\Http\Controllers\Controller;
use App\Services\BidImpactMetrics;
use App\Services\Reports\SmallGroups;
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

    /** In place of a week's figures (SmallGroups). */
    public const TOO_FEW = 'Not shown: too few people';

    public function __invoke(BidImpactMetrics $metrics, CurrentOrganization $current): StreamedResponse
    {
        // The page's district only, and the file is named after it (ADR 0047 step 2).
        $district = $current->pageDistrict();
        $m = $metrics->for(null, $district);
        $tz = config('fraud.timezone');
        $rows = [];
        foreach (['Since launch' => 'all_time', $m['month']->format('F Y').' (this month)' => 'this_month'] as $name => $period) {
            $in = $m[$period];
            $rows[] = $in['visits'] > 0 && $in['employees'] < SmallGroups::MINIMUM
                ? [$name, self::TOO_FEW, '', '', '', '', $in['employers']]
                : [$name, $in['visits'], Money::toDollars($in['spent_cents']), Money::toDollars($m['refunded'][$period]), $in['merchants'], $in['employees'], $in['employers']];
        }
        foreach ($m['weeks'] as $week) {
            $name = 'Week of '.$week['start']->copy()->setTimezone($tz)->format('Y-m-d');
            $rows[] = $week['enough']
                ? [$name, $week['visits'], Money::toDollars($week['cents']), Money::toDollars($week['refunded_cents']), '', '', '']
                : [$name, self::TOO_FEW, '', '', '', '', ''];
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
