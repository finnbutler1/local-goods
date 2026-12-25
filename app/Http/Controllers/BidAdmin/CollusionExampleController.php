<?php

namespace App\Http\Controllers\BidAdmin;

use App\Http\Controllers\Controller;
use App\Models\Redemption;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Services\Fraud\CollusionExample;
use App\Support\CurrentOrganization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admins' "Run a collusion example" button (ADR 0016). One real AI call
 * per press, rate-limited on the route. Judges are refused by the route's
 * role check, BlockJudgeWrites and this gate, and never see the button.
 * Demo world only (ADR 0047 step 3): a BID admin of a real district gets
 * 404 and nothing changes; the platform admin runs it in the demo district.
 */
class CollusionExampleController extends Controller
{
    public function __invoke(Request $request, CollusionExample $example, CurrentOrganization $current, FormSubmissions $forms): Response
    {
        $district = $current->pageDistrict();
        abort_unless(CollusionExample::availableIn($district), 404);

        Gate::authorize('run-collusion-example');

        return $forms->once($request, FormSubmissions::COLLUSION_EXAMPLE, ['district' => $district->id], function (FormAttempt $attempt) use ($example, $district) {
            try {
                $example->run($district, fn (Redemption $redemption) => $attempt->finish(['id' => $redemption->id]));
            } catch (InvalidArgumentException $e) {
                return redirect()->route('bid-admin.dashboard')->with('error', $e->getMessage());
            }

            return null;
        });
    }
}
