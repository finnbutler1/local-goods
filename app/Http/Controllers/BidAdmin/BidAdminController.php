<?php

namespace App\Http\Controllers\BidAdmin;

use App\Http\Controllers\Controller;
use App\Models\Redemption;
use App\Support\CurrentOrganization;
use App\Support\WaitingForAPerson;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

/**
 * Fraud Review: the BID admin sees payments at merchants in their own
 * district only (ADR 0047 step 2); the platform admin sees every district.
 *
 * Every undecided payment comes first, the longest wait first, however old.
 * What was decided or cleared lately is below.
 */
class BidAdminController extends Controller
{
    /** How many decided or cleared payments show under the waiting ones. */
    public const RECENT = 25;

    public const WAITING_PER_PAGE = 25;

    /** The waiting list's page number, in the address. */
    public const PAGE = 'waiting';

    private const WITH = ['merchant', 'employee.employer', 'decision', 'stripePayout', 'items', 'demoActivity'];

    public function __invoke(Request $request, CurrentOrganization $current): View|RedirectResponse
    {
        $district = $current->listDistrict();
        $scoped = fn () => Redemption::query()->when($district, fn ($q) => $q->inDistrict($district));

        $waiting = WaitingForAPerson::payments($district)->with(self::WITH)->oldest()->oldest('id')
            ->paginate(self::WAITING_PER_PAGE, ['*'], self::PAGE)->fragment('waiting-payments-heading');
        if ($waiting->currentPage() > $waiting->lastPage()) {
            // The last payment on that page was just decided: keep the message about it.
            $request->session()->reflash();

            return redirect()->to($waiting->url($waiting->lastPage()));
        }
        $example = session('collusion_example') ? $scoped()->with(self::WITH)->find(session('collusion_example')) : null;

        return view('bid-admin.dashboard', [
            'bid' => $current->bid(),
            'district' => $current->pageDistrict(),
            'waiting' => $waiting,
            'recent' => $scoped()->where('status', '!=', Redemption::STATUS_UNDER_REVIEW)->with(self::WITH)->latest()->latest('id')->take(self::RECENT)->get(),
            'scoredCount' => $scoped()->where('scored_by', '!=', 'seed')->count(),
            'example' => $example,
            'exampleUrl' => $example === null ? null : self::addressOf($example, $waiting),
        ]);
    }

    /** Where the collusion example is: just made, so if it waits it is last in the waiting list. */
    private static function addressOf(Redemption $example, LengthAwarePaginator $waiting): string
    {
        $page = $example->isUnderReview() ? $waiting->lastPage() : 1;

        return ($page === $waiting->currentPage() ? '' : route('bid-admin.dashboard', [self::PAGE => $page]))."#redemption-{$example->id}";
    }
}
