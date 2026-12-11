<?php

namespace App\Http\Controllers\BidAdmin;

use App\Http\Controllers\Controller;
use App\Services\BidImpactMetrics;
use App\Support\CurrentOrganization;
use Illuminate\View\View;

/**
 * The BID impact page: what the program did for the district, from the
 * ledger only, rolled up from the same numbers as each employer/HR dashboard
 * (ADR 0017). Employees are counted, never named. Judges can read it. Only
 * the page's district counts (ADR 0047 step 2): the BID admin's own, the
 * demo district for judges and the platform admin.
 */
class ImpactController extends Controller
{
    public function __invoke(BidImpactMetrics $metrics, CurrentOrganization $current): View
    {
        $district = $current->pageDistrict();

        return view('bid-admin.impact', [
            'bid' => $current->bid(),
            'district' => $district,
            'viewingAsPlatform' => $current->viewingDemoAsPlatform(),
            'impact' => $metrics->for(null, $district),
            'source' => config('impact.recirculation'),
        ]);
    }
}
