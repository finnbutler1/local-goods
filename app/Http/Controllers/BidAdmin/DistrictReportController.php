<?php

namespace App\Http\Controllers\BidAdmin;

use App\Http\Controllers\Concerns\SendsReports;
use App\Http\Controllers\Controller;
use App\Models\Bid;
use App\Services\Reports\DistrictReport;
use App\Services\Reports\Period;
use App\Support\CurrentOrganization;
use App\Support\HonestyLabels;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The BID's impact report (ADR 0060), for the district this page is about. No employer is named. */
class DistrictReportController extends Controller
{
    use SendsReports;

    public function show(Request $request, CurrentOrganization $current): View
    {
        [$report, $choices] = $this->report($request, $current);

        return $this->page($report, $choices, 'bid-admin.reports',
            'What the program did for the district, for a month or a quarter. Employers and employees are counted, never named.', ['kicker' => 'BID', 'district' => true]);
    }

    public function csv(Request $request, CurrentOrganization $current): StreamedResponse
    {
        return $this->file($this->report($request, $current)[0]);
    }

    private function report(Request $request, CurrentOrganization $current): array
    {
        $district = $current->pageDistrict();
        $bid = Bid::where('district_id', $district->id)->first();
        $reports = new DistrictReport($district, $bid ? $bid->name.' BID' : $district->name);
        $choices = $reports->choices();

        return [$reports->for(Period::pick($request->query('period'), $choices, now(config('fraud.timezone'))), $this->honesty(HonestyLabels::demoForDistrict($district))), $choices];
    }
}
