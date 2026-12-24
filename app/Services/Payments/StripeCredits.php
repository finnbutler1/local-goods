<?php

namespace App\Services\Payments;

use App\Models\CreditLedgerEntry as E;
use App\Models\CreditPurchase;
use Illuminate\Support\Facades\DB;

/**
 * How many of an employer's credits were bought through Stripe and are still
 * unused (ADR 0051): bought, less spent through a Stripe payout, refunded, or
 * taken back; a sale refunded to an employee counts as unused again. Worked
 * out every time, never stored. Read-only.
 *
 * It matters only for an employer that also has simulated credits (demo, or
 * bought while Stripe was off). Those have no money behind them, so they must
 * never settle what Stripe really took or pay for a real transfer. Nothing
 * takes, collects, refunds or pays out more through Stripe than this, so when
 * Stripe takes money that isn't there, a shortfall is always open to settle.
 *
 * With only Stripe credits this is never below the unspent balance plus what
 * its employees hold, so the limit never applies.
 */
final class StripeCredits
{
    /** Call with the employer locked. */
    public static function leftCents(int $employerId): int
    {
        $purchases = CreditPurchase::where('employer_id', $employerId)->where('status', CreditPurchase::STATUS_PAID)->get();
        if ($purchases->isEmpty()) {
            return 0;
        }
        $ids = $purchases->modelKeys();

        // The whole sale: the transfer and the merchant fee held back from it.
        $spent = (int) DB::table('merchant_payouts')->whereIn('credit_purchase_id', $ids)->sum(DB::raw('amount_cents + fee_cents'));
        $backWithEmployees = (int) DB::table('credit_ledger_entries as e')->join('merchant_payouts as p', 'p.redemption_id', '=', 'e.redemption_id')
            ->whereIn('p.credit_purchase_id', $ids)->where('e.type', E::TYPE_REFUND)->sum('e.amount_cents');
        // Negative lines: taken, less returned.
        $taken = -(int) DB::table('credit_ledger_entries')->whereIn('credit_purchase_id', $ids)
            ->whereIn('type', [E::TYPE_STRIPE_CREDITS_TAKEN, E::TYPE_STRIPE_CREDITS_RETURNED, E::TYPE_SHORTFALL_COLLECTED])->sum('amount_cents');

        return (int) $purchases->sum('amount_cents') - $spent + $backWithEmployees - (int) $purchases->sum(fn (CreditPurchase $p) => $p->refundedCents()) - $taken;
    }
}
