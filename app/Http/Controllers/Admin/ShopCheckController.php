<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\MerchantApplication;
use App\Models\MerchantApplicationEvent;
use App\Models\MerchantStatusChange;
use App\Services\Districts\Checks\ApplicationChecks;
use App\Services\Districts\ShopConfirmations;
use App\Services\Forms\FormResults;
use App\Support\Confirmations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shop Checks (ADR 0058): shops that finished Stripe setup and wait for a
 * person at Local Goods. Platform admin only; the page says what to compare
 * in the Stripe Dashboard, and what to do when it isn't shown there. Reads
 * stored data only, never Stripe.
 */
class ShopCheckController extends Controller
{
    public function index(): View
    {
        return view('admin.shop-checks', [
            'waiting' => Merchant::whereNotNull('confirmation_needed_at')->orderBy('confirmation_needed_at')->orderBy('id')->get(),
            'done' => MerchantStatusChange::with(['merchant', 'changedBy'])->where('action', MerchantStatusChange::CONFIRMED)->latest('id')->limit(20)->get(),
        ]);
    }

    public function show(Merchant $merchant): View
    {
        $history = MerchantStatusChange::with('changedBy')->where('merchant_id', $merchant->id)->orderBy('id')->get();
        abort_if($history->whereIn('action', MerchantStatusChange::CHECKS)->isEmpty(), 404);   // a shop from before these checks
        $application = MerchantApplication::where('merchant_id', $merchant->id)->first();

        return view('admin.shop-check', [
            'merchant' => $merchant,
            'application' => $application,
            'statement' => $application?->statement(),
            'licence' => $application === null ? [] : array_intersect_key(ApplicationChecks::newest($application), ['licence' => 1, 'licence_address' => 1, 'licence_name' => 1]),
            'approval' => $application === null ? null : MerchantApplicationEvent::with('actorUser')->where('merchant_application_id', $application->id)
                ->where('to_status', MerchantApplication::BID_APPROVED)->latest('id')->first(),
            'history' => $history,
            'shown' => ShopConfirmations::shown($merchant),
            'note' => ShopConfirmations::noteFor($merchant),
        ]);
    }

    public function confirm(Request $request, Merchant $merchant, ShopConfirmations $confirmations): Response
    {
        $data = $request->validateWithBag('confirm', [
            'reason' => ['required', 'string', 'min:5', 'max:1000'], 'shown' => ['required', 'string', 'size:64'], 'compared' => ['accepted'],
        ], ['compared.accepted' => 'Tick this once you have compared the names.', 'shown.*' => 'Reload the page and look at the shop again.']);
        $wasLive = $merchant->isApprovedAndLive();
        $done = $merchant->name.' is confirmed. '.($wasLive ? 'Its payouts can be sent again.' : 'It is live: employees can spend credits there.');
        $back = redirect()->route('admin.shop-checks.show', $merchant);

        if ($merchant->confirmation_needed_at !== null && ($ask = Confirmations::confirmShop($merchant)->unconfirmed($request))) {
            return $ask;
        }
        try {
            $confirmations->confirm($merchant, $request->user(), $data['reason'], $data['shown']);
        } catch (InvalidArgumentException $e) {
            return ShopConfirmations::isRepeat($merchant->refresh(), $request->user(), $data['reason'])
                ? $back->with('status', $merchant->name.' is confirmed.'.FormResults::SENT_BEFORE)
                : $back->with('error', $e->getMessage());
        }

        return $back->with('status', $done);
    }

    public function tellShop(Request $request, Merchant $merchant, ShopConfirmations $confirmations): RedirectResponse
    {
        $note = $request->validateWithBag('tell', ['note' => ['required', 'string', 'min:5', 'max:1000']])['note'];
        $back = redirect()->route('admin.shop-checks.show', $merchant);

        try {
            $new = $confirmations->tellShop($merchant, $request->user(), $note);
        } catch (InvalidArgumentException $e) {
            return $back->with('error', $e->getMessage());
        }

        return $back->with('status', $merchant->name.' sees your note on its dashboard and status page.'.($new ? '' : FormResults::SENT_BEFORE));
    }
}
