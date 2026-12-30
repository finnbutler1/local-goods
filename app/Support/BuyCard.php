<?php

namespace App\Support;

use App\Http\Controllers\Employer\EmployerDashboardController;
use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Services\Sandbox\Sandbox;
use App\Services\Sandbox\SandboxStripe;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * What employer.partials.buy-card needs, on the employer dashboard and a
 * residential building's home (ADR 0062). Reads only.
 */
final class BuyCard
{
    /** @return array<string, mixed> */
    public static function data(Request $request, Employer $employer): array
    {
        return [
            'stripe' => StripeMode::active(),
            'paymentsBlocked' => StripeMode::blocked(),
            // Stripe.js's key for the card form: the live one on the live site, the
            // sandbox account's inside a sandbox (where the live one is blank). Never both.
            'checkoutKey' => StripeMode::active() ? (string) config('services.stripe.key') : SandboxStripe::publishableKey(),
            'buy' => self::state($request, $employer),
            // "Buy the missing $X" (ADR 0061) only fills in the form.
            'buyAmount' => is_string($amount = $request->query('buy')) && preg_match(substr(EmployerDashboardController::DOLLARS, 6), $amount) === 1 ? $amount : null,
            'employerFee' => EmployerDashboardController::employerFeeState($employer),
        ];
    }

    /**
     * Back from Stripe's embedded Checkout (?checkout=returned&purchase=…):
     * once Stripe's signed webhook has marked it paid, the green toast says
     * so. Until then the Buy credits card shows "Confirming with Stripe…"
     * and checks by itself (buyState), so there is no toast yet.
     */
    public static function message(Request $request, Employer $employer): void
    {
        $purchase = $request->query('checkout') === 'returned' ? self::purchaseFromQuery($employer, 'purchase') : null;

        if ($purchase?->isStripe()) {
            $request->session()->now('status', Money::format($purchase->amount_cents)." in credits added (Stripe test mode, {$purchase->reference}".EmployerDashboardController::feeClause($purchase, 'charged').'). Ready to give.');
        }

        // Left Stripe's hosted page without paying (a sandbox's cancel_url, ADR 0045 addendum).
        $left = Sandbox::active() && $request->query('checkout') === 'left' ? self::purchaseFromQuery($employer, 'purchase') : null;
        if ($left?->isPending()) {
            $request->session()->now('notice', "Payment not finished. Nothing was charged for {$left->reference}; it is waiting under Purchases. Press Continue paying to go back to Stripe, or Cancel.");
        }
    }

    /**
     * What the Buy credits card shows: "paying" (Stripe's card form for this
     * purchase), "confirming" (paid at Stripe, waiting for the webhook),
     * "cancelled" (the form again, filled in, with Try again) or the plain
     * form. Paying is only for someone who may buy; judges see the form.
     *
     * @return array{state: string, purchase: ?CreditPurchase}
     */
    private static function state(Request $request, Employer $employer): array
    {
        // Live Stripe, or a sandbox with its own account's embedded card form (ADR 0045 addendum).
        $paying = (StripeMode::active() || SandboxStripe::embeddedAvailable()) && Gate::allows('manage-employer-program') ? self::purchaseFromQuery($employer, 'pay') : null;
        $returned = $request->query('checkout') === 'returned' ? self::purchaseFromQuery($employer, 'purchase') : null;
        $cancelled = self::purchaseFromQuery($employer, 'cancelled');

        return match (true) {
            (bool) $paying?->isPending() => ['state' => 'paying', 'purchase' => $paying],
            (bool) $returned?->isPending() => ['state' => 'confirming', 'purchase' => $returned],
            (bool) $cancelled?->isCancelled() => ['state' => 'cancelled', 'purchase' => $cancelled],
            default => ['state' => 'form', 'purchase' => null],
        };
    }

    private static function purchaseFromQuery(Employer $employer, string $key): ?CreditPurchase
    {
        $reference = request()->query($key);

        return is_string($reference) && $reference !== ''
            ? $employer->creditPurchases()->where('reference', $reference)->first()
            : null;
    }
}
