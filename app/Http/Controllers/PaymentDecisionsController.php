<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Employee\ResolvesEmployee;
use App\Services\Reviews\PaymentDecisions;
use App\Support\OrderAlertCursor;
use App\Support\SaleAlert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What an open wallet or shop page asks every few seconds (resources/js/
 * decisions.js): has a payment that waited been decided since? Only that
 * person's own payments; nothing is written. Same words for every reason.
 */
class PaymentDecisionsController extends Controller
{
    use ResolvesEmployee;

    public function forEmployee(Request $request): JsonResponse
    {
        return $this->answer($request, PaymentDecisions::ofEmployee($this->employee($request)));
    }

    public function forMerchant(Request $request): JsonResponse
    {
        $merchant = SaleAlert::merchantFor($request->user());
        abort_if($merchant === null, 403);

        return $this->answer($request, PaymentDecisions::ofMerchant($merchant));
    }

    private function answer(Request $request, PaymentDecisions $decisions): JsonResponse
    {
        $data = $request->validate([
            'after' => ['required', 'integer', 'min:0'],
            'scope' => ['required', 'string', 'regex:'.OrderAlertCursor::SCOPE_PATTERN],
        ]);

        return response()->json($decisions->since((int) $data['after'], $data['scope']))->header('Cache-Control', 'no-store, private');
    }
}
