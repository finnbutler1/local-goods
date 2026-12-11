<?php

namespace App\Http\Controllers\BidAdmin;

use App\Http\Controllers\Controller;
use App\Services\Fraud\CollusionExample;
use App\Support\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * The admins' "Run a collusion example" button (ADR 0016). One real AI call
 * per press, rate-limited on the route. Judges are refused by the route's
 * role check, BlockJudgeWrites and this gate, and never see the button.
 * Demo world only (ADR 0047 step 3): a BID admin of a real district gets
 * 404 and nothing changes; the platform admin runs it in the demo district.
 */
class CollusionExampleController extends Controller
{
    public function __invoke(CollusionExample $example, CurrentOrganization $current): RedirectResponse
    {
        $district = $current->pageDistrict();
        abort_unless(CollusionExample::availableIn($district), 404);

        Gate::authorize('run-collusion-example');

        try {
            $redemption = $example->run($district);
        } catch (InvalidArgumentException $e) {
            return redirect()->route('bid-admin.dashboard')->with('error', $e->getMessage());
        }

        return redirect()->to(route('bid-admin.dashboard').'#redemption-'.$redemption->id)
            ->with('collusion_example', $redemption->id);
    }
}
