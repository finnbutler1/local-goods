<?php

namespace App\Http\Controllers\BidAdmin;

use App\Http\Controllers\Controller;
use App\Models\MerchantChangeRequest;
use App\Services\Districts\Checks\ApplicationChecks;
use App\Services\Districts\Checks\ReviewChecklist;
use App\Services\Districts\ShopChanges;
use App\Services\Forms\FormResults;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Deciding a shop's new name or address (ADR 0058), from its page under Shops. */
class ShopChangeController extends Controller
{
    public function recheck(Request $request, MerchantChangeRequest $merchantChangeRequest, ShopChanges $changes): RedirectResponse
    {
        return $this->attempt($merchantChangeRequest, fn () => $changes->recheck($merchantChangeRequest, $request->user()), 'The checks ran again. The results are below.');
    }

    public function approve(Request $request, MerchantChangeRequest $merchantChangeRequest, ShopChanges $changes): RedirectResponse
    {
        Gate::authorize('manage', $merchantChangeRequest->merchant);
        $data = $request->validateWithBag('change', [
            'reason' => ['required', 'string', 'min:5', 'max:1000'], 'seen' => ['required', 'string', 'size:64'],
            'explanations' => ['nullable', 'array:'.implode(',', array_keys(ApplicationChecks::LINES))], 'explanations.*' => ['nullable', 'string', 'max:500'],
        ], ['seen.*' => 'Reload the page and look at the request again.']);
        $why = array_map(fn ($t) => trim((string) $t), $data['explanations'] ?? []);
        if ($merchantChangeRequest->isOpen() && ($open = ShopChanges::unexplained($merchantChangeRequest, $why)) !== []) {
            throw ValidationException::withMessages(array_fill_keys(array_map(fn ($line) => 'explanations.'.$line, $open), ReviewChecklist::EXPLAIN))->errorBag('change');
        }

        return $this->attempt($merchantChangeRequest, fn () => $changes->approve($merchantChangeRequest, $request->user(), $data['reason'], $data['seen'], $why),
            'Approved. The new details are in use. Payouts wait until Local Goods has checked the shop again.',
            fn () => ShopChanges::isRepeat($merchantChangeRequest->refresh(), $request->user(), MerchantChangeRequest::APPROVED, $data['reason']));
    }

    public function decline(Request $request, MerchantChangeRequest $merchantChangeRequest, ShopChanges $changes): RedirectResponse
    {
        Gate::authorize('manage', $merchantChangeRequest->merchant);
        $reason = $request->validateWithBag('change', ['reason' => ['required', 'string', 'min:5', 'max:1000']])['reason'];

        return $this->attempt($merchantChangeRequest, fn () => $changes->decline($merchantChangeRequest, $request->user(), $reason), 'Not approved. The shop keeps its old details and reads your reason.',
            fn () => ShopChanges::isRepeat($merchantChangeRequest->refresh(), $request->user(), MerchantChangeRequest::DECLINED, $reason));
    }

    private function attempt(MerchantChangeRequest $change, Closure $step, string $done, ?Closure $repeat = null): RedirectResponse
    {
        Gate::authorize('manage', $change->merchant);
        $back = redirect()->route('bid-admin.shops.show', $change->merchant_id);

        try {
            $step();
        } catch (InvalidArgumentException $e) {
            return $repeat !== null && $repeat() ? $back->with('status', $done.FormResults::SENT_BEFORE) : $back->with('error', $e->getMessage());
        }

        return $back->with('status', $done);
    }
}
