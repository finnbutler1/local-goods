<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Services\PayCodes;
use App\Services\Reviews\PaymentDecisions;
use App\Support\MerchantGroups;
use App\Support\OldWalletLinks;
use App\Support\PlacesToSpend;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Explore (ADR 0066): the first page an employee or resident sees, with the
 * shops their credits can be spent at. Opening it or a shop's page writes
 * nothing, and the search runs in the browser (resources/js/explore.js).
 */
class ExploreController extends Controller
{
    use ResolvesEmployee;

    /** Decided payments listed here; the Wallet has the rest. */
    public const DECIDED = 3;

    public function show(Request $request, PayCodes $codes): View
    {
        $employee = $this->employee($request);
        $places = PlacesToSpend::of($employee);
        $group = MerchantGroups::known((string) $request->string('group'));
        $decided = PaymentDecisions::ofEmployee($employee)->recent();

        return view('employee.explore', [
            'employee' => $employee,
            'building' => $employee->employer->isBuilding(),
            'balance' => $employee->balanceCents(),
            'shops' => $places->all,
            'groups' => $places->groups(),
            'group' => $group,
            'shown' => $places->all->filter(fn (Merchant $m) => $group === '' || MerchantGroups::groupOf((string) $m->category) === $group)->count(),
            'payAgain' => $places->payAgain(),
            'newToYou' => $places->newToYou(),
            'liveCode' => $codes->liveFor($employee)?->load('merchant'),
            'waiting' => $employee->waitingPayments()->get(),
            'decided' => $decided->take(self::DECIDED),
            'moreDecided' => $decided->count() > self::DECIDED,
        ]);
    }

    /** /employee, where everything was until ADR 0066. Its links work for good, and a message on its way comes along. */
    public function oldWallet(Request $request): RedirectResponse
    {
        $request->session()->reflash();

        return redirect()->to(OldWalletLinks::to($request) ?? route('explore'));
    }
}
