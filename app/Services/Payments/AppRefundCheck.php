<?php

namespace App\Services\Payments;

use App\Models\CorrectionAction;
use App\Models\CreditLedgerEntry;

/**
 * Puts every card refund the app sent next to what Stripe has. Finds the one
 * the code before ADR 0051 left behind (it failed after it had gone through,
 * and its request stayed "completed"), and one whose result never arrived.
 * Read-only: it writes nothing, here or in Stripe.
 */
class AppRefundCheck
{
    public function __construct(private StripeGateway $stripe) {}

    /**
     * @return array{checked: int, stuck: list<array{correction: int, purchase: string, employer: string, cents: int, refund: string, what: string, proposal: string}>}
     *
     * @throws StripeGatewayException when Stripe can't be read
     */
    public function run(): array
    {
        $actions = CorrectionAction::where('kind', CorrectionAction::KIND_CARD_REFUND)->whereNotNull('stripe_id')
            ->with(['correction', 'creditPurchase.employer'])->orderBy('id')->get();
        $out = ['checked' => $actions->count(), 'stuck' => []];
        $inStripe = [];

        foreach ($actions as $action) {
            $payment = $action->creditPurchase->stripe_payment_intent_id;
            $refund = collect($inStripe[$payment] ??= $this->stripe->findRefunds($payment))->firstWhere('id', $action->stripe_id);
            $failed = in_array($refund['status'] ?? null, ['failed', 'canceled'], true);
            $wentThrough = $this->wentThroughInTheLedger($action);

            [$what, $proposal] = match (true) {
                $refund === null => ['Stripe has no such refund.', 'Look for it in the Stripe Dashboard first.'],
                $failed && $wentThrough && $action->status === CorrectionAction::STATUS_FAILED => ['It failed in Stripe after it had gone through, and the request still says completed.',
                    'Send this to whoever maintains the ledger. It needs an "'.CreditLedgerEntry::TYPE_EMPLOYER_REFUND_RETURNED.'" line, and the request open again so it can be retried or closed. The employer is still owed this money.'],
                $failed && $wentThrough => ['It failed in Stripe, and we still show it as refunded.',
                    'In Stripe, find the refund.failed event of this refund and resend it to our webhook. The request then opens again to be retried or closed. The employer is still owed this money.'],
                ($refund['status'] ?? null) === 'succeeded' && ! $wentThrough => ['Stripe refunded it, and we still show it as not finished.',
                    'If it was sent in the last few minutes, wait and run this again. Otherwise, in Stripe, find the refund.created or refund.updated event of this refund and resend it to our webhook. The request then completes.'],
                default => [null, null],
            };
            if ($what !== null) {
                $out['stuck'][] = ['correction' => $action->correction_id, 'purchase' => $action->creditPurchase->reference, 'employer' => $action->creditPurchase->employer->name,
                    'cents' => $action->amount_cents, 'refund' => $action->stripe_id, 'what' => $what, 'proposal' => $proposal];
            }
        }

        return $out;
    }

    /** Refunded, and not marked as returned since. */
    private function wentThroughInTheLedger(CorrectionAction $action): bool
    {
        $lines = CreditLedgerEntry::where('correction_id', $action->correction_id)->where('credit_purchase_id', $action->credit_purchase_id);

        return (clone $lines)->where('type', CreditLedgerEntry::TYPE_EMPLOYER_REFUNDED)->count()
            > (clone $lines)->where('type', CreditLedgerEntry::TYPE_EMPLOYER_REFUND_RETURNED)->count();
    }
}
