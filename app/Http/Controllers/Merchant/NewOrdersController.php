<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\Redemption;
use App\Support\Money;
use App\Support\OrderAlertCursor;
use App\Support\SaleAlert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Merchant sale pop-up: the rows added to this merchant's "Redemptions
 * received" list since the last one the open page knew about, both to-go
 * orders and pay-code payments, every status. Initials, amount and items
 * only; no other merchant's data, and nothing is written. Which merchant:
 * SaleAlert::merchantFor (the signed-in merchant; in a sandbox, the one being
 * viewed as, whatever role the shared session has now).
 *
 * The cursor is the highest id the tab has seen in `scope` (OrderAlertCursor).
 * From the same scope: sales with a higher id. From another scope (the live
 * site before a sandbox, or a sandbox before Start over): sales since `since`,
 * the time of that tab's last answer, at most an hour back. Without `after` it
 * only says where the list stands now. `latest` is read before the list and
 * caps it, so the answer never names a sale it doesn't also list or count.
 */
class NewOrdersController extends Controller
{
    public const LIMIT = 5;

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'after' => ['nullable', 'integer', 'min:0'],
            'scope' => ['nullable', 'string', 'regex:'.OrderAlertCursor::SCOPE_PATTERN],
            'since' => ['nullable', 'integer', 'min:0', 'max:9999999999'],
        ]);

        $merchant = SaleAlert::merchantFor($request->user());
        abort_if($merchant === null, 403);
        $scope = OrderAlertCursor::scope();
        $now = Carbon::now();
        $list = [];
        $more = 0;
        // `latest` first, and the list capped at it: every sale up to `latest` is then in `orders`
        // or counted in `more`. Read the other way round, a sale committed between the two reads
        // was in `latest` but not in `orders`, and the tab jumped past it without a pop-up (live,
        // 2026-12-10: after=1962 answered latest 1963 with no orders).
        $latest = OrderAlertCursor::latestFor($merchant);

        if (isset($data['after'])) {
            $fresh = OrderAlertCursor::sales($merchant)->where('id', '<=', $latest);
            // A tab without a scope is one from before scopes: same database, as before.
            if (! isset($data['scope']) || $data['scope'] === $scope) {
                $fresh->where('id', '>', (int) $data['after']);
            } elseif (isset($data['since'])) {
                $since = Carbon::createFromTimestamp((int) $data['since'])->max($now->copy()->subMinutes(OrderAlertCursor::LOOKBACK_MINUTES));
                $fresh->where('created_at', '>=', $since);
            } else {
                $fresh->whereRaw('1 = 0');
            }

            $more = max(0, (clone $fresh)->count() - self::LIMIT);
            $list = $fresh->with(['employee', 'items', 'decision'])->orderBy('id')->limit(self::LIMIT)->get()->map(fn (Redemption $r) => [
                'id' => $r->id,
                'kind' => $r->channel === Redemption::CHANNEL_IN_PERSON ? 'payment' : 'to_go_order',
                'state' => match (true) {
                    $r->isApproved() => 'received',
                    $r->isUnderReview() => 'waiting_for_review',
                    $r->isCancelled() => 'cancelled',
                    default => 'denied',
                },
                'initials' => $r->employee->initials(),
                'amount' => Money::format($r->amount_cents),
                'summary' => $r->itemsSummary(),
                'message' => OrderAlertCursor::message($r),
                'url' => route('merchant.dashboard', ['order' => $r->id]).'#order-'.$r->id,
            ])->all();
        }

        return response()->json([
            'merchant' => $merchant->name,
            'latest' => $latest,
            'scope' => $scope,
            'now' => $now->getTimestamp(),
            'orders' => $list,
            'more' => $more,
        ])->header('Cache-Control', 'no-store, private');
    }
}
