<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Services\PayCodes;
use App\Services\Sandbox\Sandbox;
use App\Support\PayPage;
use App\Support\PlacesToSpend;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\MessageBag;

/**
 * One shop, for someone who can spend there now (ADR 0066): what it sells,
 * where it is, and both ways to pay. Any other shop, whether closed,
 * suspended, in another district or made up, gives the same "isn't available"
 * page, so the address says nothing about it. Who looked is never recorded.
 */
class ShopPageController extends Controller
{
    use ResolvesEmployee;

    public function show(Request $request, int $merchant, PayCodes $codes): Response
    {
        $employee = $this->employee($request);
        $balance = $employee->balanceCents();
        $errors = $request->session()->get('errors');
        $shop = PlacesToSpend::of($employee)->find($merchant);
        if ($shop === null) {
            return response()->view('employee.shop-unavailable', [
                'balance' => $balance,
                // Someone who was paying when the shop stopped: what the form said.
                'why' => $errors?->first('merchant_id') ?: $errors?->getBag(PayCodeController::ERRORS)->first('pay_merchant_id'),
            ], 404);
        }

        $menu = $shop->products()->available()->get();
        $payErrors = $errors?->getBag(PayCodeController::ERRORS);
        $liveCode = $codes->liveFor($employee)?->load('merchant');
        $asked = $request->query('pay');

        return response()->view('employee.shop', [
            'employee' => $employee,
            'building' => $employee->employer->isBuilding(),
            'balance' => $balance,
            'shop' => $shop,
            'menu' => $menu,
            // Order to go when there is a menu to order from, else Pay in person. A link, a form that came back or a live code can say otherwise.
            'way' => match (true) {
                $payErrors?->any() === true, $liveCode?->merchant_id === $shop->id => PayPage::IN_PERSON,
                in_array($asked, PayPage::WAYS, true) => $asked,
                default => $menu->isNotEmpty() ? PayPage::TO_GO : PayPage::IN_PERSON,
            },
            // A fictional shop's address is a real block with somebody else on it.
            'fictional' => $shop->is_demo || Sandbox::active(),
            'suspicious' => $request->boolean('suspicious') && $balance > 0,
            'liveCode' => $liveCode,
            'payErrors' => $payErrors ?? new MessageBag,
        ]);
    }
}
