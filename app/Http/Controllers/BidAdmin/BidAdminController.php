<?php

namespace App\Http\Controllers\BidAdmin;

use App\Http\Controllers\Controller;
use App\Models\Redemption;
use App\Support\CurrentOrganization;
use Illuminate\View\View;

/**
 * Fraud Review: the BID admin sees payments at merchants in their own
 * district only (ADR 0047 step 2); the platform admin sees every district.
 */
class BidAdminController extends Controller
{
    public function __invoke(CurrentOrganization $current): View
    {
        $district = $current->listDistrict();
        $scoped = fn () => Redemption::query()->when($district, fn ($q) => $q->inDistrict($district));

        $redemptions = $scoped()->with(['merchant', 'employee.employer', 'decision', 'stripePayout', 'items', 'demoActivity'])
            ->latest()
            ->latest('id')
            ->take(25)
            ->get();

        return view('bid-admin.dashboard', [
            'bid' => $current->bid(),
            'district' => $current->pageDistrict(),
            'redemptions' => $redemptions,
            'heldCount' => $scoped()->where('status', Redemption::STATUS_UNDER_REVIEW)->count(),
            'scoredCount' => $scoped()->where('scored_by', '!=', 'seed')->count(),
            'exampleId' => session('collusion_example'),
        ]);
    }
}
