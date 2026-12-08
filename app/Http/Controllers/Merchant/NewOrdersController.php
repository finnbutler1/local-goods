<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\Redemption;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * New-order alert: the orders this merchant has received since the last one the
 * open dashboard knew about. Initials and amount only; no other merchant's data,
 * and nothing is written. Without `after` it only says where the list stands now.
 */
class NewOrdersController extends Controller
{
    use ResolvesMerchant;

    public const LIMIT = 5;

    /** Approved and held orders count; a rejected one is not an order the merchant fills. */
    private const STATUSES = [Redemption::STATUS_APPROVED, Redemption::STATUS_UNDER_REVIEW];

    public function __invoke(Request $request): JsonResponse
    {
        $request->validate(['after' => ['nullable', 'integer', 'min:0']]);

        $merchant = $this->merchant($request);
        $orders = $merchant->redemptions()->whereIn('status', self::STATUSES);

        $latest = (int) (clone $orders)->max('id');
        $list = [];
        $more = 0;

        if ($request->filled('after')) {
            $fresh = (clone $orders)->where('id', '>', (int) $request->query('after'));
            $more = max(0, (clone $fresh)->count() - self::LIMIT);
            $list = $fresh->with('employee')->orderBy('id')->limit(self::LIMIT)->get()->map(fn (Redemption $r) => [
                'id' => $r->id,
                'initials' => $r->employee->initials(),
                'amount' => Money::format($r->amount_cents),
                'status' => $r->status,
                'channel' => $r->channel,
                'url' => route('merchant.dashboard', ['order' => $r->id]).'#order-'.$r->id,
            ])->all();
        }

        return response()->json(['latest' => $latest, 'orders' => $list, 'more' => $more])
            ->header('Cache-Control', 'no-store, private');
    }
}
