<?php

namespace App\Services\Payments;

use App\Models\CreditLedgerEntry;
use App\Models\MerchantPayout;
use App\Models\OperatingSweep;
use App\Services\Corrections\CorrectionProcessor;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * Did the ledger ever book a transfer reversal at the wrong amount (ADR
 * 0051)? Before ADR 0051 a partial reversal was booked as the whole
 * transfer. Puts every transfer and sweep we sent next to the reversals
 * Stripe has for it. Read-only: it writes nothing, here or in Stripe, and
 * only words the correcting line a person would have to approve.
 */
class ReversalCheck
{
    public function __construct(private StripeGateway $stripe) {}

    /**
     * @return array{checked: int, reversed: int, wrong: list<array{what: string, transfer: string, stripe_cents: int, ledger_cents: int, proposal: string}>}
     *
     * @throws StripeGatewayException when Stripe can't be read
     */
    public function run(): array
    {
        $payouts = MerchantPayout::stripe()->whereNotNull('stripe_transfer_id')->with('merchant')->orderBy('id')->get();
        $sweeps = OperatingSweep::whereNotNull('stripe_transfer_id')->orderBy('id')->get();
        $records = $payouts->concat($sweeps);
        $out = ['checked' => $records->count(), 'reversed' => 0, 'wrong' => []];
        if ($records->isEmpty()) {
            return $out;
        }

        // Every transfer since our first, with no cap: "nothing wrong" must mean all were read.
        $since = Carbon::parse($records->min('created_at'))->subDay()->getTimestamp();
        $transfers = collect($this->stripe->listTransfers($since, PHP_INT_MAX))->keyBy('id');

        foreach ($records as $record) {
            $transfer = $transfers->get($record->stripe_transfer_id);
            // A line on a transfer Stripe no longer has is wrong too: nothing came back for it.
            $made = ($transfer['amount_reversed'] ?? 0) > 0 ? collect($this->stripe->findReversals($record->stripe_transfer_id)) : collect();
            [$forRefunds, $dashboard] = $made->partition(fn ($r) => CorrectionProcessor::madeReversal($r));
            $payout = $record instanceof MerchantPayout;
            $what = $payout ? 'Payout #'.$record->id.' to '.$record->merchant->name : 'Sweep #'.$record->id.' to Local Goods Operating';

            $pairs = [[(int) $dashboard->sum('amount'), (int) $record->reversalLines()->sum('amount_cents'),
                $payout ? CreditLedgerEntry::TYPE_PAYOUT_REVERSED : CreditLedgerEntry::TYPE_OPERATING_SWEEP_REVERSED, 'reversed in the Dashboard']];
            if ($payout) {
                $pairs[] = [(int) $forRefunds->sum('amount'), (int) CreditLedgerEntry::where('merchant_payout_id', $record->id)
                    ->where('type', CreditLedgerEntry::TYPE_REFUND_REVERSAL)->sum('amount_cents'), CreditLedgerEntry::TYPE_REFUND_REVERSAL, 'reversed for refunds'];
            }

            foreach ($pairs as [$stripe, $ledger, $type, $how]) {
                $out['reversed'] += $stripe > 0 || $ledger > 0 ? 1 : 0;
                if ($stripe !== $ledger) {
                    $out['wrong'][] = ['what' => $what.', '.$how, 'transfer' => $record->stripe_transfer_id, 'stripe_cents' => $stripe, 'ledger_cents' => $ledger,
                        'proposal' => $type === CreditLedgerEntry::TYPE_REFUND_REVERSAL ? 'See this transfer on Reconciliation first: a refund\'s lines belong together.'
                            : 'One new ledger line, '.$type.', of '.($stripe < $ledger ? '-' : '+').Money::format(abs($stripe - $ledger)).' on '
                                .($payout ? $record->merchant->name.'\'s account' : 'the Local Goods account').'. No existing line changes.'];
                }
            }
        }

        return $out;
    }
}
