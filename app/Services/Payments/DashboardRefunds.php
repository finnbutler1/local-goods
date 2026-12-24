<?php

namespace App\Services\Payments;

use App\Models\BidProgramFeePayment;
use App\Models\CorrectionAction;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Models\StripeChange;
use App\Models\StripeMovement;
use App\Services\Corrections\CorrectionProcessor;
use App\Services\CreditLedger;
use App\Support\Money;
use App\Support\StripeEnvironment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Card payments refunded in the Stripe Dashboard, not by the app (ADR 0051):
 * a credit purchase, or the BID program fee.
 *
 * Works like TransferReversals. The event is only a prompt to look: read()
 * asks Stripe for the payment's refunds before the database transaction, and
 * throws if it can't, so nothing is saved and Stripe sends the event again.
 * Inside it, lock() comes first, then record() books each time Stripe moved
 * money once, by its balance transaction: out when the refund was made (even
 * while it is pending), and back in if it failed.
 *
 * Credits come off the employer's unspent balance first, then any fee on the
 * purchase, never below zero and never from an employee or a merchant. What
 * can't be taken is an open shortfall (OpenShortfalls) until a platform admin
 * settles it (ShortfallSettlements). Money that comes back clears an open
 * shortfall first, then repays what Local Goods covered, then returns as
 * credits and fees.
 *
 * Refunds the app made are never booked here: CorrectionProcessor does that.
 */
class DashboardRefunds
{
    public const NOT_USD = 'not_in_usd';

    public const NO_MOVEMENT = 'no_balance_transaction';

    public const MORE_THAN_PAID = 'more_than_the_payment';

    /** Stripe says the refund failed but doesn't show the money coming back. */
    public const NOT_RETURNED = 'failed_but_not_returned';

    private const OVER = ['failed', 'canceled'];

    public function __construct(private StripeGateway $stripe, private CreditLedger $ledger, private OperatingSweeps $sweeps) {}

    /**
     * Before the transaction: the payment of ours this refund is about and
     * every refund Stripe has on it now, or null when there is nothing for
     * record() to do (the app made it, or the payment isn't ours).
     *
     * @return array{purchase: ?CreditPurchase, fee: ?BidProgramFeePayment, payment: string, read_at_ms: int, refunds: list<array<string, mixed>>}|null
     *
     * @throws StripeGatewayException when Stripe can't be read
     */
    public function read(array $refund): ?array
    {
        $payment = $refund['payment_intent'] ?? null;
        if (! is_string($payment) || $payment === '' || isset($refund['metadata']['lg_correction_key']) || CorrectionProcessor::madeRefund($refund)) {
            return null;
        }

        $purchase = CreditPurchase::where('stripe_payment_intent_id', $payment)->first();
        $fee = $purchase === null ? BidProgramFeePayment::where('stripe_payment_intent_id', $payment)->first() : null;

        if ($purchase === null && $fee === null) {
            // Not a payment recorded here: another environment's, or one whose own event is still on its way. Only the payment says.
            $metadata = $this->stripe->retrievePaymentIntent($payment)['metadata'] ?? [];
            if (StripeEnvironment::of($metadata) === StripeEnvironment::OTHER) {
                return null;
            }
            $purchase = CreditPurchase::where('payment_token', $metadata['lg_purchase_token'] ?? '-')->first();
            $fee = $purchase === null ? BidProgramFeePayment::where('payment_token', $metadata['lg_bid_fee_token'] ?? '-')->first() : null;
        }

        return $purchase === null && $fee === null ? null : $this->readFor($purchase, $fee, $payment);
    }

    /** Before the transaction that records a payment: its refunds, if one was already waiting for it. @throws StripeGatewayException */
    public function readWaiting(array $paymentIntent): ?array
    {
        $payment = (string) ($paymentIntent['id'] ?? '');
        $waiting = self::waiting($payment)->first();

        return $waiting === null ? null : $this->readFor($waiting->creditPurchase, $waiting->bidProgramFeePayment, $payment);
    }

    private function readFor(?CreditPurchase $purchase, ?BidProgramFeePayment $fee, string $payment): array
    {
        $at = now()->getTimestampMs();

        return ['purchase' => $purchase, 'fee' => $fee, 'payment' => $payment, 'read_at_ms' => $at, 'refunds' => $this->stripe->findRefunds($payment)];
    }

    /** May this use earned fees? Then it must not run beside a sweep (OperatingSweeps::exclusively). */
    public static function touchesFees(array $read): bool
    {
        return $read['fee'] !== null || $read['purchase']->feeCents() > 0;
    }

    /** First in the transaction, before any plain read: employer, then purchase (the order in StripeFunding). */
    public function lock(array $read): void
    {
        if ($read['purchase'] !== null) {
            Employer::whereKey($read['purchase']->employer_id)->lockForUpdate()->first();
            CreditPurchase::whereKey($read['purchase']->id)->lockForUpdate()->first();
        } else {
            BidProgramFeePayment::whereKey($read['fee']->id)->lockForUpdate()->first();
        }
    }

    /**
     * Books what isn't booked yet of every Dashboard refund in $read, or
     * saves it as waiting when the payment itself isn't recorded yet.
     *
     * @return array{outcomes: list<string>, check: bool} check: run the full solvency check after the commit
     */
    public function record(array $read, string $via = StripeMovement::VIA_WEBHOOK): array
    {
        $target = ($read['purchase'] ?? $read['fee'])->refresh();
        $paid = $target instanceof CreditPurchase ? $target->isStripe() : $target->isPaid();

        if ($paid ? $target->stripe_payment_intent_id !== $read['payment'] : ! $target->isPending()) {
            // Its credits were never given (a cancelled purchase, or a second payment), so there is nothing to take back.
            return ['outcomes' => ['ignored: a refund of '.$read['payment'].', a payment Local Goods never credited (see reconciliation)'], 'check' => false];
        }

        $out = ['outcomes' => [], 'check' => false];
        $refunds = collect($read['refunds'])->reject(fn ($r) => isset($r['metadata']['lg_correction_key']) || CorrectionProcessor::madeRefund($r))
            ->sortBy([['created', 'asc'], ['id', 'asc']])->values();

        foreach ($refunds as $refund) {
            $this->one($target, $paid, $refund, $read['read_at_ms'], $via, $out);
        }

        return $out;
    }

    private function one(CreditPurchase|BidProgramFeePayment $target, bool $paid, array $refund, int $readAt, string $via, array &$out): void
    {
        $id = $refund['id'];
        $status = (string) ($refund['status'] ?? '');
        $over = in_array($status, self::OVER, true);
        $left = self::movementId($refund['balance_transaction'] ?? null);
        $back = self::movementId($refund['failure_balance_transaction'] ?? null);
        $change = StripeChange::where('stripe_id', $id)->first();

        if ($left === null && $back === null && $status !== 'succeeded') {
            $out['outcomes'][] = 'refund '.$id.' is '.str_replace('_', ' ', $status).'; Stripe has moved no money for it';

            return;
        }

        $booked = $change?->movements()->pluck('balance_transaction_id')->all() ?? [];
        $problem = match (true) {
            strtolower((string) ($refund['currency'] ?? '')) !== 'usd' => self::NOT_USD,
            $left === null => self::NO_MOVEMENT,
            $over && $back === null => self::NOT_RETURNED,
            ! in_array($left, $booked, true) && $back === null && $paid
                && self::goneCents($target) + (int) $refund['amount'] > ($target instanceof CreditPurchase ? $target->totalCents() : $target->amount_cents) => self::MORE_THAN_PAID,
            default => null,
        };
        $state = match (true) {
            $problem !== null => StripeChange::STATE_FLAGGED,
            ! $paid => StripeChange::STATE_WAITING,
            default => StripeChange::STATE_RECORDED,
        };

        // An older look at Stripe never overwrites what a newer one saw. The movements below are safe in any order.
        $change ??= new StripeChange(['kind' => StripeChange::KIND_REFUND, 'stripe_id' => $id]);
        if (! $change->exists || $readAt >= $change->read_at_ms) {
            $change->fill([
                'stripe_parent_id' => $refund['payment_intent'],
                $target instanceof CreditPurchase ? 'credit_purchase_id' : 'bid_program_fee_payment_id' => $target->id,
                'amount_cents' => (int) $refund['amount'], 'currency' => strtolower((string) $refund['currency']), 'status' => $status,
                'reason' => $problem, 'state' => $state, 'read_at_ms' => $readAt,
                'stripe_created_at' => isset($refund['created']) ? Carbon::createFromTimestamp($refund['created']) : null,
            ])->save();
        }

        if ($problem !== null) {
            Log::critical('A refund made in Stripe is not in the ledger as Stripe shows it; a person must check', ['refund' => $id, 'payment' => $refund['payment_intent'], 'why' => $problem]);
            $out['outcomes'][] = 'flagged, not recorded: refund '.$id.' ('.$problem.')';
            $out['check'] = true;

            return;
        }
        if (! $paid) {
            $out['outcomes'][] = 'refund '.$id.' is waiting for its payment '.$refund['payment_intent'].' to be recorded';

            return;
        }

        $new = false;
        if (! in_array($left, $booked, true)) {
            $this->take($target, $change, $left, (int) $refund['amount'], $via, $out);
            $new = true;
        }
        if ($back !== null && ! in_array($back, $booked, true)) {
            $this->giveBack($change, $back, (int) $refund['amount'], $via, $out);
            $new = true;
        }
        if ($new) {
            $out['check'] = true;
        } else {
            $out['outcomes'][] = 'dashboard refund already recorded: '.$id;
        }
    }

    /** Stripe took the money: credits first, then the fee, each only as far as there is something to take. */
    private function take(CreditPurchase|BidProgramFeePayment $target, StripeChange $change, string $movementId, int $cents, string $via, array &$out): void
    {
        [$creditPart, $feePart] = $target instanceof CreditPurchase ? self::split($target, $cents) : [0, $cents];
        $movement = $change->movements()->create(['balance_transaction_id' => $movementId, 'type' => StripeMovement::TYPE_REFUND,
            'amount_cents' => -$cents, 'occurred_at' => $change->stripe_created_at, 'recorded_via' => $via]);
        $movement->setRelation('change', $change);

        $credits = $target instanceof CreditPurchase ? min($creditPart, max(0, $target->employer->balanceCents())) : 0;
        $fees = min($feePart, $this->sweeps->stripeEarnedAvailable());
        $this->ledger->recordStripePaymentMovement($movement, $credits, $fees);

        $short = $cents - $credits - $fees;
        $out['outcomes'][] = 'dashboard refund recorded: '.$change->stripe_id.' '.Money::format($cents).($short > 0 ? ', '.Money::format($short).' of it an open shortfall' : '');
        if ($short > 0) {
            Log::critical('A refund made in Stripe left a shortfall; a platform admin must settle it', ['refund' => $change->stripe_id, 'short_cents' => $short]);
        }
    }

    /** The refund failed, so Stripe put the money back. */
    private function giveBack(StripeChange $change, string $movementId, int $cents, string $via, array &$out): void
    {
        $was = OpenShortfalls::of($change->id);
        $movement = $change->movements()->create(['balance_transaction_id' => $movementId, 'type' => StripeMovement::TYPE_REFUND_FAILED,
            'amount_cents' => $cents, 'occurred_at' => now(), 'recorded_via' => $via]);
        $movement->setRelation('change', $change);

        $left = $cents - min($cents, $was['open']);
        $repaid = min($left, $was['covered']);
        $credits = min($left - $repaid, $was['credits']);
        $fees = min($left - $repaid - $credits, $was['fees']);
        $this->ledger->recordStripePaymentMovement($movement, $credits, $fees, $repaid);

        $out['outcomes'][] = 'dashboard refund failed: '.$change->stripe_id.' '.Money::format($cents).' is back, '.Money::format($credits).' of it as credits';
    }

    /**
     * Which part of a refund is credits and which is the fee: credits first,
     * up to what this purchase has not given back yet, then the fee.
     *
     * @return array{0: int, 1: int}
     */
    private static function split(CreditPurchase $purchase, int $cents): array
    {
        $gone = self::goneCents($purchase);
        $feeTaken = -(int) CreditLedgerEntry::where('credit_purchase_id', $purchase->id)
            ->whereIn('type', [CreditLedgerEntry::TYPE_STRIPE_FEES_TAKEN, CreditLedgerEntry::TYPE_STRIPE_FEES_RETURNED])->sum('amount_cents');
        $fees = min(max(0, $purchase->feeCents() - $feeTaken), $cents - min($cents, max(0, $purchase->amount_cents - $gone)));

        return [$cents - $fees, $fees];
    }

    /** What has already left this payment: refunds the app made that Stripe has, and Dashboard refunds booked here. */
    private static function goneCents(CreditPurchase|BidProgramFeePayment $target): int
    {
        if ($target instanceof CreditPurchase) {
            return $target->takenInStripeCents() + (int) CorrectionAction::where('credit_purchase_id', $target->id)->where('kind', CorrectionAction::KIND_CARD_REFUND)
                ->where(fn ($q) => $q->where('status', CorrectionAction::STATUS_SUCCEEDED)
                    ->orWhere(fn ($p) => $p->where('status', CorrectionAction::STATUS_PROCESSING)->whereNotNull('stripe_id')))->sum('amount_cents');
        }

        return -(int) StripeMovement::whereHas('change', fn ($q) => $q->where('bid_program_fee_payment_id', $target->id))->sum('amount_cents');
    }

    public static function waiting(string $payment)
    {
        return StripeChange::where('kind', StripeChange::KIND_REFUND)->where('state', StripeChange::STATE_WAITING)->where('stripe_parent_id', $payment)->orderBy('id');
    }

    /** Stripe sends an id, or the whole object when expanded. */
    public static function movementId(mixed $id): ?string
    {
        $id = is_array($id) ? ($id['id'] ?? null) : $id;

        return is_string($id) && $id !== '' ? $id : null;
    }
}
