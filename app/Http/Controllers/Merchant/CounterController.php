<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Support\CounterStage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The counter page (ADR 0059): scan or type the customer's code, check the
 * amount, confirm, next customer. The only page that may use the camera
 * (SecurityHeaders). Everything it sends goes to the pay code routes
 * (PayCodeController); these two only read.
 */
class CounterController extends Controller
{
    use ResolvesMerchant;

    public function show(Request $request): Response
    {
        $merchant = $this->merchant($request);

        // Never kept by the browser: Back must not bring an old "Hand over the order" back.
        return response()->view('merchant.counter', ['merchant' => $merchant, 'stage' => CounterStage::now($merchant, $request->session())])
            ->header('Cache-Control', 'no-store, private');
    }

    /** What the page should show now: asked while a payment is checked, and after a lost connection. */
    public function now(Request $request): JsonResponse
    {
        Gate::authorize('take-payments');
        $stage = CounterStage::now($this->merchant($request), $request->session());

        return response()->json(['stage' => $stage->name, 'html' => $stage->html()])->header('Cache-Control', 'no-store, private');
    }
}
