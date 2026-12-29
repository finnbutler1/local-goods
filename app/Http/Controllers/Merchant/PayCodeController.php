<?php

namespace App\Http\Controllers\Merchant;

use App\Exceptions\RedemptionAlreadyReviewed;
use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Models\RedemptionDecision;
use App\Services\Forms\FormResults;
use App\Services\PayCodes;
use App\Services\RedemptionReviewService;
use App\Services\Sandbox\Sandbox;
use App\Support\Confirmations;
use App\Support\CounterStage;
use App\Support\MerchantFee;
use App\Support\Money;
use App\Support\PaymentStatus;
use App\Support\PayoutOutcome;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The merchant's side of paying in person (ADR 0026): type the customer's
 * pay code, check the amount, then Confirm payment or Decline. Confirming
 * is an ordinary redemption through RedemptionService (Redemption Fraud
 * Detection, TransferGate, Stripe test transfer), marked "in person".
 *
 * After a good lookup only the pay code's id is kept in the session, never
 * the code, and Confirm or Decline only work on that same id. The counter page
 * (ADR 0059) sends the same forms and gets what to show next as JSON.
 */
class PayCodeController extends Controller
{
    use ResolvesMerchant;

    /** The id of the pay code this merchant just looked up. */
    public const SESSION_KEY = 'merchant_pay_code_id';

    /** The redemption just confirmed, for the "done" card. Not a toast key. */
    public const RESULT_KEY = 'merchant_pay_result_id';

    public const FEE_CHANGED = 'The Local Goods fee changed since you looked this code up. Check the amounts again, then confirm.';

    public const STILL_CHECKING = 'This payment is still being checked. It shows under your payments once it is done. If it isn\'t there in a few minutes, nothing was charged and the customer needs a new code.';

    public function lookup(Request $request, PayCodes $codes): JsonResponse|RedirectResponse
    {
        Gate::authorize('take-payments');
        $merchant = $this->merchant($request);

        try {
            $data = $request->validate(['pay_code' => ['required', 'string', 'max:20'], 'by' => ['nullable', Rule::in([PayCode::BY_SCAN, PayCode::BY_TYPING])]], ['pay_code.required' => 'Type the customer\'s pay code.']);
            $payCode = $codes->lookup($merchant, $data['pay_code'], $data['by'] ?? PayCode::BY_TYPING);
        } catch (ValidationException $e) {
            throw $e->redirectTo($this->back());
        }

        $request->session()->put(self::SESSION_KEY, $payCode->id);

        return $this->onCounter($request, $merchant) ?? redirect()->to($this->back());
    }

    /**
     * "Use the code I just made" (ADR 0059): the sandbox is one browser, so
     * nobody can scan its own screen. Sandbox only, and only for the shop
     * being viewed as; from here on it is the ordinary lookup.
     */
    public function useMine(Request $request, PayCodes $codes): RedirectResponse
    {
        abort_unless(Sandbox::active(), 404);
        Gate::authorize('take-payments');
        $merchant = $this->merchant($request);

        try {
            $mine = $codes->newestLiveAt($merchant);
            $payCode = $codes->lookup($merchant, (string) $mine?->code);
        } catch (ValidationException $e) {
            throw $e->redirectTo($this->back());
        }
        $request->session()->put(self::SESSION_KEY, $payCode->id);

        return redirect()->to($this->back());
    }

    public function confirm(Request $request, PayCode $payCode, PayCodes $codes): JsonResponse|RedirectResponse
    {
        Gate::authorize('take-payments');
        $merchant = $this->merchant($request);

        // Pressed twice (ADR 0052): the code is the one-time key, so the answer is the payment it already made.
        if ($this->isConfirmedHere($payCode, $merchant)) {
            return $this->onCounter($request, $merchant) ?? $this->confirmedBefore($payCode);
        }
        $this->ensureLookedUp($request, $payCode);

        // The merchant is charged the Local Goods fee they were shown (ADR 0029). If it changed since, they look again first.
        $fee = MerchantFee::current();
        if ($fee->changeId !== (int) $request->input('fee_change', 0)) {
            throw ValidationException::withMessages(['pay_code' => self::FEE_CHANGED])->redirectTo($this->back());
        }

        // The session keeps the code: the counter page asks how it went, also after a lost connection, and
        // Confirm can be pressed again if the check broke off. The code itself can only ever pay once.
        try {
            $redemption = $codes->confirm($payCode, $merchant, $fee);
        } catch (ValidationException $e) {
            // The other press claimed the code between the check above and here.
            if ($this->isConfirmedHere($payCode->refresh(), $merchant)) {
                return $this->onCounter($request, $merchant) ?? $this->confirmedBefore($payCode);
            }
            $request->session()->forget(self::SESSION_KEY);

            throw $e->redirectTo($this->back());
        }

        return $this->onCounter($request, $merchant) ?? $this->confirmed($redemption);
    }

    /** The counter page's script asked, so the answer is what to show now; null for an ordinary form. */
    private function onCounter(Request $request, Merchant $merchant): ?JsonResponse
    {
        if (! $request->expectsJson()) {
            return null;
        }
        $stage = CounterStage::now($merchant, $request->session());

        return response()->json(['stage' => $stage->name, 'html' => $stage->html()])->header('Cache-Control', 'no-store, private');
    }

    /** Only this shop's own code; anyone else's gets the usual "Code not valid." */
    private function isConfirmedHere(PayCode $payCode, Merchant $merchant): bool
    {
        return $payCode->merchant_id === $merchant->id && $payCode->status === PayCode::STATUS_USED;
    }

    private function confirmedBefore(PayCode $payCode): RedirectResponse
    {
        return $payCode->redemption !== null
            ? $this->confirmed($payCode->redemption, FormResults::SENT_BEFORE)
            : redirect()->to($this->back())->with('notice', self::STILL_CHECKING);
    }

    private function confirmed(Redemption $redemption, string $also = ''): RedirectResponse
    {
        $redemption->load(['employee', 'merchant', 'items']);
        $for = $redemption->itemsSummary();
        $what = Money::format($redemption->amount_cents).($for ? " ({$for})" : '')." from {$redemption->employee->initials()} at {$redemption->merchant->name}";

        return redirect()->to($this->back())->with(self::RESULT_KEY, $redemption->id)->with(...match (true) {
            $redemption->isApproved() => ['status', "Approved: {$what}. ".PayoutOutcome::sentence($redemption).$also],
            // Only a late second press can find this: someone has decided or cancelled since.
            $redemption->isRejected() => ['notice', PaymentStatus::of($redemption)->heading().": {$what}. ".PaymentStatus::of($redemption)->shopCharged().$also],
            default => ['notice', "Waiting for a person: {$what}. ".PaymentStatus::of($redemption)->shopCharged().' '.PaymentStatus::of($redemption)->shopNext().$also],
        });
    }

    public function decline(Request $request, PayCode $payCode, PayCodes $codes): JsonResponse|RedirectResponse
    {
        Gate::authorize('take-payments');
        $merchant = $this->merchant($request);
        $this->ensureLookedUp($request, $payCode);
        $request->session()->forget(self::SESSION_KEY);

        $codes->decline($payCode, $merchant);

        return $this->onCounter($request, $merchant) ?? redirect()->to($this->back())
            ->with('status', 'Pay code declined: '.Money::format($payCode->amount_cents)." from {$payCode->employee->initials()} at {$merchant->name}. Nothing was charged.");
    }

    /**
     * "Cancel this payment": a held in-person payment here, because the
     * customer paid another way (ADR 0026). The credits go back to them
     * through the same path as a "no purchase happened" denial; no transfer
     * ever, and it can't be approved later.
     */
    public function cancelHeld(Request $request, Redemption $redemption, RedemptionReviewService $reviews): Response
    {
        Gate::authorize('take-payments');
        abort_unless(RedemptionDecision::mayCancel($request->user(), $redemption), 404);

        if ($redemption->isUnderReview() && ($ask = Confirmations::cancelHeldPayment($redemption)->unconfirmed($request))) {
            return $ask;
        }

        try {
            $reviews->cancel($redemption, $request->user());
        } catch (RedemptionAlreadyReviewed) {
            if (RedemptionDecision::isRepeat($redemption, $request->user(), RedemptionDecision::CANCEL, returnsTo: 'employee')) {
                return redirect()->to($this->back())->with('status', self::cancelled($redemption).FormResults::SENT_BEFORE);
            }

            return redirect()->to($this->back())->with('error', 'Nothing changed: this payment was already decided.');
        }

        return redirect()->to($this->back())->with('status', self::cancelled($redemption));
    }

    private static function cancelled(Redemption $redemption): string
    {
        return 'Payment cancelled: '.Money::format($redemption->amount_cents)
            ." back to {$redemption->employee->initials()}'s credits at {$redemption->merchant->name}. You aren't owed it.";
    }

    /** "Enter a different code" and "Next customer": forget the one looked up. */
    public function clear(Request $request): JsonResponse|RedirectResponse
    {
        $merchant = $this->merchant($request);
        $request->session()->forget(self::SESSION_KEY);

        return $this->onCounter($request, $merchant) ?? redirect()->to($this->back());
    }

    /** Only the code this merchant just looked up; anything else is the same "Code not valid." */
    private function ensureLookedUp(Request $request, PayCode $payCode): void
    {
        if ((int) $request->session()->get(self::SESSION_KEY) !== $payCode->id) {
            throw ValidationException::withMessages(['pay_code' => PayCodes::NOT_VALID])->redirectTo($this->back());
        }
    }

    /** A form on the counter page (its hidden field `counter`) goes back there. */
    private function back(): string
    {
        return request()->boolean('counter') ? route('merchant.counter') : route('merchant.dashboard').'#take-payment';
    }
}
