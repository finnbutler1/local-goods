<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaymentLimitChange;
use App\Services\PaymentLimitPasswordNeeded;
use App\Services\PaymentLimitSettings;
use App\Support\Money;
use App\Support\PaymentLimits;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View as ViewFacade;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Payment Limits (ADR 0053): the automatic limits and every change to them.
 * Platform admin only, in two steps (review writes nothing, then confirm);
 * raising a limit asks for the password in the second. Staff by initials only.
 */
class PaymentLimitController extends Controller
{
    public function index(): View
    {
        return $this->page();
    }

    /** Step 1: check the new limits and show what changes. Writes nothing. */
    public function review(Request $request): View
    {
        Gate::authorize('change-payment-limits');
        $data = $request->validate([
            'payment' => ['required', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'daily' => ['required', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'payment.regex' => 'Enter dollars like 50 or 50.00.',
            'daily.regex' => 'Enter dollars like 75 or 75.00.',
        ]);
        $new = new PaymentLimits(Money::toCents($data['payment']), Money::toCents($data['daily']));

        if ($new->paymentCents > PaymentLimits::MAX_CENTS) {
            throw ValidationException::withMessages(['payment' => 'The limit for one payment can be at most '.Money::format(PaymentLimits::MAX_CENTS).'.']);
        }
        if ($new->dailyCents > PaymentLimits::MAX_CENTS) {
            throw ValidationException::withMessages(['daily' => 'The 24-hour total can be at most '.Money::format(PaymentLimits::MAX_CENTS).'.']);
        }
        if (! $new->isValid()) {
            throw ValidationException::withMessages(['daily' => 'The 24-hour total must be at least the limit for one payment.']);
        }

        return $this->page(['new' => $new, 'reason' => trim($data['reason'])]);
    }

    /** Step 2: the confirmed change, against the limits that were reviewed. */
    public function store(Request $request, PaymentLimitSettings $settings): Response
    {
        Gate::authorize('change-payment-limits');
        $data = $request->validate([
            'payment_cents' => ['required', 'integer', 'min:0', 'max:'.PaymentLimits::MAX_CENTS],
            'daily_cents' => ['required', 'integer', 'min:0', 'max:'.PaymentLimits::MAX_CENTS, 'gte:payment_cents'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'reviewed_change_id' => ['required', 'integer', 'min:0'],
            'confirm' => ['accepted'],
            'limits_password' => ['nullable', 'string'],
        ], ['confirm.accepted' => 'Tick the box to confirm the change.']);
        $new = new PaymentLimits((int) $data['payment_cents'], (int) $data['daily_cents']);

        try {
            $settings->change($request->user(), $new, $data['reason'], (int) $data['reviewed_change_id'], $data['limits_password'] ?? null);
        } catch (PaymentLimitPasswordNeeded $e) {
            // The same review again, so nothing has to be typed twice but the password.
            // Shared, not passed to the one view: <x-field> and <x-error-summary> read the shared errors.
            ViewFacade::share('errors', (new ViewErrorBag)->put('default', new MessageBag(['limits_password' => $e->getMessage()])));

            return response($this->page(['new' => $new, 'reason' => $data['reason']]), 422);
        } catch (InvalidArgumentException $e) {
            return redirect()->route('admin.payment-limits')->with('error', $e->getMessage());
        }

        return redirect()->route('admin.payment-limits')->with('status', 'Payment limits changed to '.$new->label().'. Applies to new payments only.');
    }

    /** @param  array{new: PaymentLimits, reason: string}|null  $review */
    private function page(?array $review = null): View
    {
        $changes = PaymentLimitChange::with('changedBy')->latest('id')->get();
        $current = PaymentLimits::current();

        return view('admin.payment-limits', [
            'current' => $current,
            'changes' => $changes,
            'newestId' => (int) $changes->first()?->id,
            'review' => $review,
            'needsPassword' => $review !== null && PaymentLimitSettings::needsPassword($current, $review['new']),
        ]);
    }
}
