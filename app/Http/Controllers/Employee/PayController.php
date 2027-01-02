<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Services\PayCodes;
use App\Support\PayPage;
use App\Support\PlacesToSpend;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\MessageBag;
use Illuminate\View\View;

/**
 * Pay (ADR 0066): the live pay code or the payment just made, and both ways
 * to pay. Picking a shop opens its page, where the two forms are.
 */
class PayController extends Controller
{
    use ResolvesEmployee;

    public function show(Request $request, PayCodes $codes): View|RedirectResponse
    {
        $employee = $this->employee($request);
        $places = PlacesToSpend::of($employee);
        // Demo Tools: the whole balance at the shop visited most recently.
        if ($request->boolean('suspicious') && ($shop = $places->payAgain()->first() ?? $places->all->first()) !== null) {
            return redirect()->to(route('shops.show', ['merchant' => $shop->id, 'pay' => PayPage::TO_GO, 'suspicious' => 1]).'#redeem');
        }

        // Pay in person (ADR 0026): the live code, or how the one just shown ended.
        $payErrors = $request->session()->get('errors')?->getBag(PayCodeController::ERRORS);
        $liveCode = $codes->liveFor($employee)?->load('merchant');
        $payResult = $liveCode === null && $request->filled('pay_code')
            ? PayCode::with(['merchant', 'redemption.merchant', 'redemption.items', 'redemption.decision'])->where('employee_id', $employee->id)->find($request->integer('pay_code'))
            : null;

        return view('employee.pay', [
            'employee' => $employee,
            'building' => $employee->employer->isBuilding(),
            'balance' => $employee->balanceCents(),
            'shops' => $places->all,
            'payAgain' => $liveCode ? collect() : $places->payAgain(),
            'way' => $request->query('tab') === PayPage::TO_GO && ! $liveCode && ! $payResult && ! $payErrors?->any() ? PayPage::TO_GO : PayPage::IN_PERSON,
            'result' => Redemption::with(['merchant', 'items'])->where('employee_id', $employee->id)->find($request->session()->get('redemption_id'))
                ?? $payResult?->redemption,
            'liveCode' => $liveCode,
            'payResult' => $payResult,
            'payErrors' => $payErrors ?? new MessageBag,
        ]);
    }
}
