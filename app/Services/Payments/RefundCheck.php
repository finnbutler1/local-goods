<?php

namespace App\Services\Payments;

use App\Models\BidProgramFeePayment;
use App\Models\CreditPurchase;
use App\Models\StripeMovement;
use App\Services\Corrections\CorrectionProcessor;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * Was a card payment ever refunded in the Stripe Dashboard without the
 * ledger knowing (ADR 0051)? Before ADR 0051 every such refund was ignored.
 * Puts every refund Stripe has on a payment recorded here next to the
 * ledger. Read-only: it writes nothing, here or in Stripe, and only words
 * what booking each missed refund would do.
 */
class RefundCheck
{
    public function __construct(private StripeGateway $stripe, private OperatingSweeps $sweeps) {}

    /**
     * @return array{payments: int, refunds: int, app: int, elsewhere: int, wrong: list<array{what: string, refund: string, made: ?string, stripe_cents: int, ledger_cents: int, proposal: string}>}
     *
     * @throws StripeGatewayException when Stripe can't be read
     */
    public function run(): array
    {
        $purchases = CreditPurchase::where('status', CreditPurchase::STATUS_PAID)->with('employer')->orderBy('id')->get()->keyBy('stripe_payment_intent_id');
        $fees = BidProgramFeePayment::where('status', BidProgramFeePayment::STATUS_PAID)->orderBy('id')->get()->keyBy('stripe_payment_intent_id');
        $payments = $purchases->toBase()->merge($fees->toBase());
        $out = ['payments' => $payments->count(), 'refunds' => 0, 'app' => 0, 'elsewhere' => 0, 'wrong' => []];
        if ($payments->isEmpty()) {
            return $out;
        }

        // Every refund since our first payment, with no cap: "nothing missed" must mean all were read.
        $since = Carbon::parse($payments->min('created_at'))->subDay()->getTimestamp();
        $refunds = collect($this->stripe->listRefunds($since, PHP_INT_MAX))->sortBy([['created', 'asc'], ['id', 'asc']]);
        // What each missed refund could take now, one after the other.
        $unspent = [];
        $earned = $this->sweeps->stripeEarnedAvailable();

        foreach ($refunds as $refund) {
            $payment = $payments->get($refund['payment_intent'] ?? '');
            if ($payment === null) {
                $out['elsewhere']++;

                continue;
            }
            if (isset($refund['metadata']['lg_correction_key']) || CorrectionProcessor::madeRefund($refund)) {
                $out['app']++;

                continue;
            }
            $out['refunds']++;

            $over = in_array($refund['status'] ?? null, ['failed', 'canceled'], true);
            $left = CardPaymentChanges::movementId($refund['balance_transaction'] ?? null) !== null || ($refund['status'] ?? null) === 'succeeded';
            $stripe = $left && ! $over ? (int) $refund['amount'] : 0;
            $ledger = -(int) StripeMovement::whereHas('change', fn ($q) => $q->where('stripe_id', $refund['id']))->whereHas('ledgerEntries')->sum('amount_cents');
            if ($stripe === $ledger) {
                continue;
            }

            if ($ledger !== 0) {
                $proposal = 'Look at this refund in Stripe first: part of it is already in the ledger.';
            } elseif ($payment instanceof CreditPurchase) {
                $fee = min($payment->feeCents(), max(0, $stripe - $payment->amount_cents));
                $has = $unspent[$payment->employer_id] ??= max(0, min($payment->employer->balanceCents(), StripeCredits::leftCents($payment->employer_id)));
                $credits = min($stripe - $fee, $has);
                $unspent[$payment->employer_id] -= $credits;
                $feeTaken = min($fee, $earned);
                $earned -= $feeTaken;
                $proposal = 'Book it: '.Money::format($credits).' off '.$payment->employer->name.'\'s unspent credits'.($fee > 0 ? ', '.Money::format($feeTaken).' off fees earned' : '')
                    .self::rest($stripe - $credits - $feeTaken);
            } else {
                $taken = min($stripe, $earned);
                $earned -= $taken;
                $proposal = 'Book it: '.Money::format($taken).' off fees Local Goods earned'.self::rest($stripe - $taken);
            }

            $out['wrong'][] = [
                'what' => $payment instanceof CreditPurchase ? $payment->reference.' ('.$payment->employer->name.')' : 'BID program fee, program year '.$payment->program_year,
                'refund' => $refund['id'], 'made' => isset($refund['created']) ? Carbon::createFromTimestamp($refund['created'])->setTimezone('America/New_York')->format('M j, Y') : null,
                'stripe_cents' => $stripe, 'ledger_cents' => $ledger, 'proposal' => $proposal,
            ];
        }

        return $out;
    }

    private static function rest(int $short): string
    {
        return $short > 0 ? ', and '.Money::format($short).' left as an open shortfall.' : '. No shortfall.';
    }
}
