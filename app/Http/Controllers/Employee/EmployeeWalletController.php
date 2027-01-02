<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\Buildings\ResidentMonth;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Services\Payroll\PaycheckNote;
use App\Services\RedemptionBasket;
use App\Services\RedemptionService;
use App\Services\Reviews\PaymentDecisions;
use App\Support\Money;
use App\Support\OldWalletLinks;
use App\Support\PayPage;
use App\Support\ShowMore;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class EmployeeWalletController extends Controller
{
    use ResolvesEmployee;

    /** Wallet (ADR 0066): the balance, what waits and what was decided, every payment, and every credit in and out. */
    public function show(Request $request): View|RedirectResponse
    {
        $employee = $this->employee($request);
        // Until ADR 0066 this was a resident's only page, with paying and the shops on it too.
        if (! $request->hasAny(['history', 'all_recent']) && ($moved = OldWalletLinks::to($request)) !== null) {
            $request->session()->reflash();

            return redirect()->to($moved);
        }
        $balance = $employee->balanceCents();
        $recent = $employee->redemptions()->with(['merchant', 'decision', 'items', 'latestCorrection', 'demoActivity'])->latest()->latest('id')->when(! $request->boolean('all_recent'), fn ($q) => $q->take(ShowMore::CAP))->get();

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
            'history' => $history,
            'payNotes' => PaycheckNote::byGift($employee, $entries->pluck('credit_allocation_id')),
            'historyCount' => $employee->ledgerEntries()->count(),
            'showAllHistory' => $showAll,
            'recent' => $recent,
            'recentCount' => $employee->redemptions()->count(),
            'showAllRecent' => $request->boolean('all_recent'),
            'waiting' => $employee->waitingPayments()->get(),
            'decided' => PaymentDecisions::ofEmployee($employee)->recent(),
        ]);
    }

    public function redeem(Request $request, RedemptionService $service, FormSubmissions $forms): Response
    {
        Gate::authorize('redeem');

        try {
            return $this->order($request, $service, $forms);
        } catch (ValidationException $e) {
            // Back to the form, on the shop's page: the browser doesn't tell us which page it came from (ADR 0066).
            throw $e->redirectTo(PayPage::form(PayPage::TO_GO, $request->input('merchant_id')));
        }
    }

    private function order(Request $request, RedemptionService $service, FormSubmissions $forms): Response
    {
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
