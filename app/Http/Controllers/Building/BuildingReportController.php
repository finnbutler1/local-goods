<?php

namespace App\Http\Controllers\Building;

use App\Http\Controllers\Concerns\SendsReports;
use App\Http\Controllers\Controller;
use App\Services\Buildings\ManagedBuildings;
use App\Services\Reports\EmployerReport;
use App\Services\Reports\Period;
use App\Services\Reports\Report;
use App\Support\CurrentOrganization;
use App\Support\HonestyLabels;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A residential building's report (ADR 0062): the employer's, with a building's words, what shops were paid and gifts by occasion. */
class BuildingReportController extends Controller
{
    use SendsReports;

    public function show(Request $request, CurrentOrganization $current): View
    {
        [$report, $choices] = $this->report($request, $current);

        return $this->page($report, $choices, 'building.reports',
            'What your credits did, for a month or a quarter. Shops and residents are counted, never named.',
            ['building' => true, 'allBuildings' => ManagedBuildings::of($request->user())->count() > 1]);
    }

    public function csv(Request $request, CurrentOrganization $current): StreamedResponse
    {
        return $this->file($this->report($request, $current)[0]);
    }

    /** @return array{Report, list<Period>} */
    private function report(Request $request, CurrentOrganization $current): array
    {
        $building = $current->employer() ?? abort(404);
        $reports = new EmployerReport($building, showFees: true);
        $choices = $reports->choices();

        return [$reports->for(Period::pick($request->query('period'), $choices, now(config('fraud.timezone'))), HonestyLabels::reportNotice($building->district)), $choices];
    }
}
