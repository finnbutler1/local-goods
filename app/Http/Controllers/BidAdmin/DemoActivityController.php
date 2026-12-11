<?php

namespace App\Http\Controllers\BidAdmin;

use App\Http\Controllers\Controller;
use App\Services\DemoActivity\ActivityStatus;
use App\Support\CurrentOrganization;
use Illuminate\View\View;

/**
 * What the demo activity generator has done (ADR 0032). Read-only for
 * everyone: the BID admin, the platform admin and judges (via View as).
 * Starting and stopping it is DEMO_ACTIVITY_ENABLED in Beanstalk, never a
 * button here.
 *
 * The generator acts only in the demo district, so another district's BID
 * admin gets a plain note instead (ADR 0047 step 2).
 */
class DemoActivityController extends Controller
{
    public function __invoke(ActivityStatus $status, CurrentOrganization $current): View
    {
        if (! $current->seesDemoActivity()) {
            return view('bid-admin.demo-activity-elsewhere', ['district' => $current->pageDistrict()]);
        }

        return view('bid-admin.demo-activity', ['s' => $status->summary()]);
    }
}
