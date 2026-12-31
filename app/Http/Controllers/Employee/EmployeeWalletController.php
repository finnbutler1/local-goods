<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Services\Buildings\ResidentMonth;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Services\PayCodes;
use App\Services\Payroll\PaycheckNote;
use App\Services\RedemptionBasket;
use App\Services\RedemptionService;
use App\Services\Reviews\PaymentDecisions;
use App\Support\MerchantGroups;
use App\Support\Money;
use App\Support\ShowMore;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\MessageBag;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class EmployeeWalletController extends Controller
{
    use ResolvesEmployee;

    /** Shops in "Pay again". */
    public const PAY_AGAIN = 3;

    public function show(Request $request, PayCodes $codes): View|RedirectResponse
    {
        $employee = $this->employee($request);
        // A resident's wallet has its own address (ADR 0062); a message on its way comes along.
        $address = $employee->employer->organizationKind()->walletRoute();
        if (! $request->routeIs($address)) {
            $request->session()->reflash();

            return redirect()->route($address, $request->query());
        }
        $balance = $employee->balanceCents();
        $recent = $employee->redemptions()->with(['merchant', 'decision', 'items', 'latestCorrection', 'demoActivity'])->latest()->latest('id')->when(! $request->boolean('all_recent'), fn ($q) => $q->take(ShowMore::CAP))->get();

        // "Redeem here" on a merchant card picks that merchant in the form.
        $prefill = ['merchant_id' => $request->integer('merchant') ?: null, 'amount' => null];
        $suspicious = $request->boolean('suspicious') && $balance > 0;

        if ($suspicious) {
            // Full balance, as a whole-dollar amount, at the merchant visited most recently.
            $prefill = [
                'merchant_id' => $recent->first()?->merchant_id,
                'amount' => (string) intdiv($balance, 100),
            ];
        }

        // Only shops these credits can be spent at (the district rule, ADR 0031).
        // Taking turns through the groups, so shops and services sit near the top (MerchantGroups).
        $merchants = MerchantGroups::ordered(Merchant::redeemableFor($employee)->orderBy('name')->get());
        // Step 2 of the redeem form: the chosen merchant's menu (ADR 0023). A form sent back with errors keeps its merchant.
        $menuMerchant = $merchants->firstWhere('id', (int) $request->old('merchant_id', $prefill['merchant_id']));
        $menu = $menuMerchant?->products()->available()->get() ?? collect();
        $search = trim((string) $request->query('q', ''));
        // Filter by display group; an older ?category= link still works through its group.
        $group = MerchantGroups::known((string) $request->query('group', ''));
        if ($group === '' && filled($request->query('category'))) {
            $group = MerchantGroups::groupOf((string) $request->query('category'));
        }
        $browse = $merchants
            ->when($group !== '', fn ($list) => $list->filter(fn (Merchant $m) => MerchantGroups::groupOf((string) $m->category) === $group))
            ->when($search !== '', fn ($list) => $list->filter(fn (Merchant $m) => str_contains(mb_strtolower($m->name.' '.$m->category.' '.$m->groupLabel().' '.$m->address), mb_strtolower($search))))
            ->values();

        // Pay in person (ADR 0026): the live code, or how the one just shown ended.
        // Its form keeps its own old input (pay_merchant_id) and error bag, apart from Order to go.
        $payErrors = $request->session()->get('errors')?->getBag(PayCodeController::ERRORS);
        $liveCode = $codes->liveFor($employee)?->load('merchant');
        $payResult = $liveCode === null && $request->filled('pay_code')
            ? PayCode::with(['merchant', 'redemption.merchant', 'redemption.items', 'redemption.decision'])->where('employee_id', $employee->id)->find($request->integer('pay_code'))
            : null;
        $payMerchant = $merchants->firstWhere('id', (int) $request->old('pay_merchant_id', $request->integer('pay_merchant') ?: null));
        $tab = $request->query('tab') === 'in-person' || $liveCode || $payResult || $payMerchant || $payErrors?->any()
            ? 'in-person' : 'to-go';

        // "Pay again" (ADR 0059): the last few shops they paid and can still pay, straight to the amount.
        $payAgain = $liveCode || $payMerchant ? collect() : $employee->redemptions()
            ->whereIn('status', [Redemption::STATUS_APPROVED, Redemption::STATUS_UNDER_REVIEW])->latest()->latest('id')->take(50)->pluck('merchant_id')->unique()
            ->map(fn (int $id) => $merchants->firstWhere('id', $id))->filter()->take(self::PAY_AGAIN)->values();

        // Newest first, each with the balance right after it (from the ledger).
        $showAll = $request->boolean('history');
        $entries = $employee->ledgerEntries()->with(['redemption.merchant', 'redemption.decision'])->latest('created_at')->latest('id')->when(! $showAll, fn ($q) => $q->take(ShowMore::CAP))->get();
        $running = $balance;
        $history = $entries->map(function ($entry) use (&$running) {
            $row = ['entry' => $entry, 'balance_after' => $running];
            $running -= $entry->amount_cents;

            return $row;
        });

        return view('employee.wallet', [
            'employee' => $employee,
            'building' => $employee->employer->isBuilding(),
            'ownMonth' => $employee->employer->isBuilding() ? ResidentMonth::of($employee) : null,
            'balance' => $balance,
            'merchants' => $merchants,
            'groups' => collect(MerchantGroups::GROUPS)->filter(fn ($label, $key) => $merchants->contains(fn (Merchant $m) => MerchantGroups::groupOf((string) $m->category) === $key)),
            'browse' => $browse,
            'search' => $search,
            'group' => $group,
            'history' => $history,
            'payNotes' => PaycheckNote::byGift($employee, $entries->pluck('credit_allocation_id')),
            'historyCount' => $employee->ledgerEntries()->count(),
            'showAllHistory' => $showAll,
            'recent' => $recent,
            'recentCount' => $employee->redemptions()->count(),
            'showAllRecent' => $request->boolean('all_recent'),
            'prefill' => $prefill,
            'menuMerchant' => $menuMerchant,
            'menu' => $menu,
            'suspicious' => $suspicious,
            'result' => Redemption::with(['merchant', 'items'])->find($request->session()->get('redemption_id'))
                ?? ($payResult?->redemption),
            'tab' => $tab,
            'liveCode' => $liveCode,
            'payResult' => $payResult,
            'payAgain' => $payAgain,
            'decided' => PaymentDecisions::ofEmployee($employee)->recent(),
            'payMerchant' => $payMerchant,
            'payMenu' => $payMerchant?->products()->available()->get() ?? collect(),
            'payErrors' => $payErrors ?? new MessageBag,
        ]);
    }

    public function redeem(Request $request, RedemptionService $service, FormSubmissions $forms): Response
    {
        Gate::authorize('redeem');

        $data = $request->validate([
            'merchant_id' => ['required', 'integer', 'exists:merchants,id'],
            // Menu quantities, product id => how many (ADR 0023). The amount is the "Other amount" part.
            'items' => ['nullable', 'array', 'max:50'],
            'items.*' => ['nullable', 'integer', 'min:0', 'max:'.RedemptionBasket::MAX_QUANTITY],
            'amount' => ['nullable', 'regex:/^\d{1,4}(\.\d{1,2})?$/', 'not_regex:/^0+(\.0+)?$/'],
        ], [
            'amount.regex' => 'Enter an amount in dollars, like 12.50.',
            'amount.not_regex' => 'Enter an amount greater than zero.',
            'items.*' => 'Quantities are whole numbers from 0 to '.RedemptionBasket::MAX_QUANTITY.'.',
        ]);

        $employee = $this->employee($request);
        $cents = isset($data['amount']) ? Money::toCents($data['amount']) : 0;
        $items = RedemptionBasket::chosen($data['items'] ?? []);

        // The key first (ADR 0052): a repeat never reaches the balance check or Redemption Fraud Detection.
        return $forms->once($request, FormSubmissions::ORDER, ['employee' => $employee->id, 'merchant' => (int) $data['merchant_id'], 'items' => $items, 'cents' => $cents],
            function (FormAttempt $attempt) use ($service, $employee, $data, $items, $cents) {
                $merchant = Merchant::findOrFail($data['merchant_id']);
                $basket = RedemptionBasket::build($merchant, $items, $cents);
                $service->redeem($employee, $merchant, $basket['total_cents'], $basket['items'], tax: $basket['tax'],
                    whenRecorded: fn (Redemption $redemption) => $attempt->finish(['redemption_id' => $redemption->id]));

                return null;
            });
    }
}
