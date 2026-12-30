<?php

namespace App\Http\Controllers\Building;

use App\Enums\AuditAction;
use App\Enums\Occasion;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Employer\EmployerDashboardController;
use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Buildings\ManagedBuildings;
use App\Services\Employers\EmployerTerms;
use App\Services\Reports\EmployerReport;
use App\Services\Reports\Measures;
use App\Services\Reports\ReturnedCredit;
use App\Support\BuyCard;
use App\Support\CurrentOrganization;
use App\Support\Money;
use App\Support\PurchaseStory;
use App\Support\ShowMore;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * A residential building's home (ADR 0062): the latest finished month in one
 * sentence, buy credits, what was bought, given and is left to give, the
 * amount for each occasion, and the latest gifts. That sentence is the
 * report's own figure, under its rules; nothing else here is about spending.
 */
class BuildingHomeController extends Controller
{
    public function show(Request $request): View
    {
        $building = $this->building();
        BuyCard::message($request, $building);
        $credits = Measures::employer($building)->credits();
        $all = $request->boolean('all_given');
        $groups = EmployerDashboardController::recentAllocationGroups($building, $all ? PHP_INT_MAX : ShowMore::CAP);

        return view('building.home', BuyCard::data($request, $building) + [
            'employer' => $building,
            'latestMonth' => (new EmployerReport($building, showFees: false))->latestMonth(),
            'readOnly' => Gate::denies('manage-employer-program'),
            'termsPending' => EmployerTerms::pending($building),
            'termsRequired' => EmployerTerms::required($building),
            'termsLatest' => EmployerTerms::latest($building),
            'bought' => $credits[Measures::BOUGHT],
            'given' => $credits[Measures::GIVEN],
            'ready' => $building->readyCents(),
            'returned' => (new ReturnedCredit($building))->byMonth(),
            'refunded' => $credits[Measures::REFUNDED],
            'pending' => $building->creditPurchases()->where('status', CreditPurchase::STATUS_PENDING)->latest('id')->get(),
            'others' => self::others($request->user(), $building),
            'givingPaused' => PurchaseStory::paused($building),
            'refundCorrection' => $building->latestCorrection,
            'residents' => $building->employees()->whereNull('left_at')->count(),
            'allocationGroups' => $groups,
            'allocationGroupsTotal' => EmployerDashboardController::allocationGroupTotal($building, $groups),
            'showAllGiven' => $all,
        ]);
    }

    /** The amount each occasion gives everyone. An empty one is off; the monthly one is always there. */
    public function updateAmounts(Request $request): RedirectResponse
    {
        Gate::authorize('manage-employer-program');
        $building = $this->building();
        $dollars = [EmployerDashboardController::DOLLARS, 'not_regex:/^0+(\.0+)?$/'];
        $rules = [];
        foreach ($building->organizationKind()->occasions() as $occasion) {
            $rules[$occasion->column()] = [$occasion === Occasion::Monthly ? 'required' : 'nullable', ...$dollars];
        }
        $data = $request->validateWithBag('amounts', $rules, ['*' => 'Enter dollars, for example 100 or 62.50.', 'monthly_allowance_cents.required' => 'Enter the monthly amount.']);
        $update = array_map(fn (?string $typed) => $typed === null ? null : Money::toCents($typed), $data);

        if (EmployerTerms::pending($building) && EmployerTerms::raises($building, $update)) {
            return redirect()->to(route('building.home').'#terms')->with('error', EmployerTerms::message($building));
        }

        DB::transaction(function () use ($request, $building, $update) {
            $before = $building->only(['monthly_budget_cents', 'monthly_allowance_cents']);
            $building->update($update);
            if (($changed = $building->getChanges()) !== []) {
                AuditLog::record(AuditAction::EmployerProgramChanged, $request->user(), $building, [
                    'monthly_budget_cents' => $before['monthly_budget_cents'], 'previous_monthly_budget_cents' => $before['monthly_budget_cents'],
                    'monthly_allowance_cents' => $update['monthly_allowance_cents'], 'previous_monthly_allowance_cents' => $before['monthly_allowance_cents'],
                    'occasions_changed' => array_diff(array_keys($changed), ['monthly_allowance_cents', 'updated_at']) !== [],
                ]);
            }
        });

        return redirect()->to(route('building.home').'#amounts')->with('status', 'Amounts saved. They apply to gifts from now on. Credits already given don\'t change.');
    }

    /** @return list<array{membership: int, name: string}> the other buildings this person runs */
    private static function others(?User $user, Employer $building): array
    {
        return $user === null || $user->isReadOnly() ? [] : ManagedBuildings::memberships($user)->reject(fn ($m) => $m->organization_id === $building->id)
            ->map(fn ($m) => ['membership' => $m->id, 'name' => $m->organizationName()])->values()->all();
    }

    private function building(): Employer
    {
        return app(CurrentOrganization::class)->employer() ?? abort(404);
    }
}
