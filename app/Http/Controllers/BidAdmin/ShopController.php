<?php

namespace App\Http\Controllers\BidAdmin;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\MerchantChangeRequest;
use App\Models\MerchantStatusChange as Change;
use App\Models\Redemption;
use App\Services\Districts\ShopStatus;
use App\Services\Forms\FormResults;
use App\Services\Sandbox\Sandbox;
use App\Support\Confirmation;
use App\Support\Confirmations;
use App\Support\CurrentOrganization;
use App\Support\WaitingForAPerson;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shops (ADR 0058): each approved shop, where it stands and every step. A BID
 * admin suspends and opens again the shops of its own district; pausing
 * payouts and closing are for the platform admin. Every change asks for a
 * reason and the password. Judges read the demo district's, with the legal
 * name and license number hidden.
 */
class ShopController extends Controller
{
    public function index(Request $request, CurrentOrganization $current): View
    {
        $district = $current->listDistrict();
        $noBid = $district !== null && $district->bid === null && ! $request->user()->hasRole(Role::PlatformAdmin);

        return view('bid-admin.shops.index', [
            'shops' => Merchant::with('district')->whereNotNull('district_approved_at')
                ->when($district, fn ($q) => $q->inDistrict($district))
                ->when($noBid, fn ($q) => $q->whereRaw('1 = 0'))
                ->orderByRaw('CASE WHEN left_at IS NOT NULL THEN 2 WHEN suspended_at IS NOT NULL OR payouts_paused_at IS NOT NULL THEN 0 ELSE 1 END')
                ->orderBy('name')->orderBy('id')->get(),
            'everyDistrict' => $district === null,
            // New names and addresses nobody has decided yet: every one, the longest wait first.
            'changes' => $noBid ? collect() : WaitingForAPerson::changes($district)->with('merchant.district')->oldest()->oldest('id')->get(),
        ]);
    }

    public function show(Request $request, Merchant $merchant): View
    {
        Gate::authorize('view', $merchant);
        abort_if($merchant->district_approved_at === null, 404);
        $user = $request->user();

        return view('bid-admin.shops.show', [
            'shop' => $merchant,
            'history' => Change::with('changedBy')->where('merchant_id', $merchant->id)->orderBy('id')->get(),
            'change' => MerchantChangeRequest::where('merchant_id', $merchant->id)->where('status', MerchantChangeRequest::REQUESTED)->first()?->setRelation('merchant', $merchant),
            'pastChanges' => MerchantChangeRequest::with('decidedBy')->where('merchant_id', $merchant->id)->where('status', '!=', MerchantChangeRequest::REQUESTED)->orderBy('id')->get(),
            'owedCents' => $merchant->payableCents(),
            'heldCents' => (int) $merchant->redemptions()->where('status', Redemption::STATUS_UNDER_REVIEW)->sum('amount_cents'),
            // The people who decide. Never a judge.
            'seesNames' => Gate::allows('manage', $merchant),
            'manage' => ShopStatus::mayManage($user) && Gate::allows('manage', $merchant),
            'platform' => ShopStatus::mayManage($user) && $user->hasRole(Role::PlatformAdmin) && ! Sandbox::active(),
        ]);
    }

    public function suspend(Request $request, Merchant $merchant, ShopStatus $status): Response
    {
        return $this->change($request, $merchant, 'suspend', Change::SUSPENDED, $merchant->isTakingSales() ? Confirmations::suspendShop($merchant) : null,
            fn (string $reason) => $status->suspend($merchant, $request->user(), $reason),
            $merchant->name.' is suspended. Employees can\'t spend credits there. What it is owed is still paid.');
    }

    public function reopen(Request $request, Merchant $merchant, ShopStatus $status): Response
    {
        return $this->change($request, $merchant, 'reopen', Change::REOPENED, $merchant->suspended_at !== null ? Confirmations::reopenShop($merchant) : null,
            fn (string $reason) => $status->reopen($merchant, $request->user(), $reason),
            $merchant->name.' is open again. Employees can spend credits there.');
    }

    public function pausePayouts(Request $request, Merchant $merchant, ShopStatus $status): Response
    {
        $this->platformAdminOnly($request);

        return $this->change($request, $merchant, 'pause', Change::PAYOUTS_PAUSED, $merchant->payouts_paused_at === null ? Confirmations::pausePayouts($merchant) : null,
            fn (string $reason) => $status->pausePayouts($merchant, $request->user(), $reason),
            'Payouts to '.$merchant->name.' are paused. What it earns stays written down as owed.');
    }

    public function resumePayouts(Request $request, Merchant $merchant, ShopStatus $status): Response
    {
        $this->platformAdminOnly($request);

        return $this->change($request, $merchant, 'resume', Change::PAYOUTS_RESUMED, $merchant->payouts_paused_at !== null ? Confirmations::resumePayouts($merchant) : null,
            fn (string $reason) => $status->resumePayouts($merchant, $request->user(), $reason),
            'Payouts to '.$merchant->name.' started again.');
    }

    public function close(Request $request, Merchant $merchant, ShopStatus $status): Response
    {
        $this->platformAdminOnly($request);

        return $this->change($request, $merchant, 'close', Change::CLOSED, $merchant->left_at === null ? Confirmations::closeShop($merchant) : null,
            fn (string $reason) => $status->close($merchant, $request->user(), $reason),
            $merchant->name.' is closed. What it is owed is still paid.');
    }

    private function platformAdminOnly(Request $request): void
    {
        abort_unless($request->user()->hasRole(Role::PlatformAdmin), 403);
    }

    /** @param  Closure(string): void  $step */
    private function change(Request $request, Merchant $merchant, string $bag, string $action, ?Confirmation $confirmation, Closure $step, string $done): Response
    {
        Gate::authorize('manage', $merchant);
        $reason = $request->validateWithBag($bag, ['reason' => ['required', 'string', 'min:5', 'max:1000']])['reason'];
        $back = redirect()->route('bid-admin.shops.show', $merchant);

        if (! ShopStatus::mayManage($request->user())) {
            return $back->with('error', ShopStatus::SHARED_LOGIN);
        }
        if ($confirmation !== null && ($ask = $confirmation->unconfirmed($request))) {
            return $ask;
        }
        try {
            $step($reason);
        } catch (InvalidArgumentException $e) {
            return ShopStatus::isRepeat($merchant->refresh(), $request->user(), $action, $reason)
                ? $back->with('status', $done.FormResults::SENT_BEFORE)
                : $back->with('error', $e->getMessage());
        }

        return $back->with('status', $done);
    }
}
