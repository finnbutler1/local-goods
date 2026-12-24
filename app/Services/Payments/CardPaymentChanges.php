<?php

namespace App\Services\Payments;

use App\Models\BidProgramFeePayment;
use App\Models\CorrectionAction;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Models\StripeChange;
use App\Models\StripeMovement;
use App\Models\User;
use App\Services\Corrections\CorrectionProcessor;
use App\Services\CreditLedger;
use App\Support\Money;
use App\Support\StripeEnvironment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Card payments whose money Stripe moved without the app (ADR 0051): refunded
 * in the Stripe Dashboard, or disputed by the cardholder. A credit purchase,
 * or the BID program fee.
 *
 * Works like TransferReversals. The event is only a prompt to look: read()
 * or readDispute() asks Stripe how things stand before the database
 * transaction, and throws if it can't, so nothing is saved and Stripe sends
 * the event again. Inside it, lock() comes first, then record() books each
 * time Stripe moved money once, by its balance transaction: out when the
 * refund was made (even while it is pending) or the dispute opened, and back
 * in if the refund failed or the dispute was won.
 *
 * Credits come off the employer's unspent balance first (only what was bought
 * through Stripe: StripeCredits), then any fee on the purchase, never below zero and never from an employee or a merchant, and
 * never more in all than was paid (stillTakeable). What can't be taken is an
 * open shortfall (OpenShortfalls) until a platform admin settles it
 * (ShortfallSettlements). Money that comes back clears an open shortfall
 * first, then repays what Local Goods covered, then returns as credits and
 * fees. Stripe's dispute fee is kept on the movement to show, never booked,
 * like its card fees.
 *
 * Refunds the app made are never booked here: CorrectionProcessor does that.
 */
class CardPaymentChanges
{
    public const NOT_USD = 'not_in_usd';

    public const NO_MOVEMENT = 'no_balance_transaction';

    public const MORE_THAN_PAID = 'more_than_the_payment';

    /** Stripe says the refund failed but doesn't show the money coming back. */
    public const NOT_RETURNED = 'failed_but_not_returned';

    /** Stripe shows more coming back than it took. */
    public const MORE_RETURNED = 'more_returned_than_taken';

    private const OVER = ['failed', 'canceled'];

    public function __construct(private StripeGateway $stripe, private CreditLedger $ledger, private OperatingSweeps $sweeps) {}

    /**
     * Before the transaction: the payment of ours this refund is about and
     * every refund Stripe has on it now, or null when there is nothing for
     * record() to do (the app made it, or the payment isn't ours).
     *
     * @return array{purchase: ?CreditPurchase, fee: ?BidProgramFeePayment, payment: string, read_at_ms: int, changes: list<array<string, mixed>>}|null
     *
     * @throws StripeGatewayException when Stripe can't be read
     */
    public function read(array $refund): ?array
    {
        $payment = $refund['payment_intent'] ?? null;
        if (! is_string($payment) || $payment === '' || isset($refund['metadata']['lg_correction_key']) || CorrectionProcessor::madeRefund($refund)) {
            return null;
        }

        [$purchase, $fee] = $this->paymentOf($payment);

        return $purchase === null && $fee === null ? null : $this->readFor($purchase, $fee, $payment, [], refunds: true);
    }

    /**
     * Before the transaction: the payment of ours a dispute is about, and the
     * dispute as Stripe has it now, or null when the payment isn't ours.
     * Disputes carry none of our metadata (trial of 2026-12-23), so only the
     * payment says whose they are.
     *
     * @throws StripeGatewayException when Stripe can't be read
     */
    public function readDispute(array $dispute): ?array
    {
        $payment = $dispute['payment_intent'] ?? null;
        if (! is_string($payment) || $payment === '' || ! is_string($dispute['id'] ?? null)) {
            return null;
        }
        [$purchase, $fee] = $this->paymentOf($payment);

        return $purchase === null && $fee === null ? null : $this->readFor($purchase, $fee, $payment, [$dispute['id']], refunds: false);
    }

    /** Before the transaction that records a payment: its refunds and disputes, if one was already waiting for it. @throws StripeGatewayException */
    public function readWaiting(array $paymentIntent): ?array
    {
        $payment = (string) ($paymentIntent['id'] ?? '');
        $waiting = self::waiting($payment)->get();
        if ($waiting->isEmpty()) {
            return null;
        }

        return $this->readFor($waiting[0]->creditPurchase, $waiting[0]->bidProgramFeePayment, $payment, $waiting->where('kind', StripeChange::KIND_DISPUTE)->pluck('stripe_id')->all(),
            refunds: $waiting->contains('kind', StripeChange::KIND_REFUND));
    }

    /** @return array{0: ?CreditPurchase, 1: ?BidProgramFeePayment} which of our payments this is; neither when it isn't ours */
    private function paymentOf(string $payment): array
    {
        $purchase = CreditPurchase::where('stripe_payment_intent_id', $payment)->first();
        $fee = $purchase === null ? BidProgramFeePayment::where('stripe_payment_intent_id', $payment)->first() : null;

        if ($purchase === null && $fee === null) {
            // Not a payment recorded here: another environment's, or one whose own event is still on its way. Only the payment says.
            $metadata = $this->stripe->retrievePaymentIntent($payment)['metadata'] ?? [];
            if (StripeEnvironment::of($metadata) === StripeEnvironment::OTHER) {
                return [null, null];
            }
            $purchase = CreditPurchase::where('payment_token', $metadata['lg_purchase_token'] ?? '-')->first();
            $fee = $purchase === null ? BidProgramFeePayment::where('payment_token', $metadata['lg_bid_fee_token'] ?? '-')->first() : null;
        }

        return [$purchase, $fee];
    }

    /** @param  list<string>  $disputes */
    private function readFor(?CreditPurchase $purchase, ?BidProgramFeePayment $fee, string $payment, array $disputes, bool $refunds): array
    {
        $at = now()->getTimestampMs();
        $changes = $refunds ? collect($this->stripe->findRefunds($payment))
            ->reject(fn ($r) => isset($r['metadata']['lg_correction_key']) || CorrectionProcessor::madeRefund($r))->map(self::refund(...)) : collect();
        foreach ($disputes as $id) {
            $changes->push(self::dispute($this->stripe->retrieveDispute($id), $payment));
        }

        return ['purchase' => $purchase, 'fee' => $fee, 'payment' => $payment, 'read_at_ms' => $at,
            'changes' => $changes->sortBy([['created', 'asc'], ['id', 'asc']])->values()->all()];
    }

    /** Before the transaction: every Dashboard refund of one payment, and these disputes of it, for "Record from Stripe". @param list<string> $disputes @throws StripeGatewayException */
    public function readPayment(CreditPurchase|BidProgramFeePayment $target, array $disputes): array
    {
        return $this->readFor($target instanceof CreditPurchase ? $target : null, $target instanceof BidProgramFeePayment ? $target : null,
            (string) $target->stripe_payment_intent_id, $disputes, refunds: true);
    }

    /**
     * One refund or dispute from Stripe, judged by the same rules that book
     * it: 'moves' is each time Stripe moved money for it, 'problem' why it
     * can't be booked.
     *
     * @return array<string, mixed>
     */
    public static function asStripeHasIt(string $kind, array $object): array
    {
        return $kind === StripeChange::KIND_DISPUTE ? self::dispute($object, (string) ($object['payment_intent'] ?? '')) : self::refund($object);
    }

    /** A refund as record() needs it: what it is, each time Stripe moved money for it, and what doesn't add up. */
    private static function refund(array $refund): array
    {
        $cents = (int) $refund['amount'];
        $status = (string) ($refund['status'] ?? '');
        $left = self::movementId($refund['balance_transaction'] ?? null);
        $back = self::movementId($refund['failure_balance_transaction'] ?? null);
        $moves = array_filter([
            $left === null ? null : ['id' => $left, 'type' => StripeMovement::TYPE_REFUND, 'cents' => -$cents, 'fee' => 0, 'at' => $refund['created'] ?? null],
            $back === null ? null : ['id' => $back, 'type' => StripeMovement::TYPE_REFUND_FAILED, 'cents' => $cents, 'fee' => 0, 'at' => null],
        ]);

        return self::change(StripeChange::KIND_REFUND, $refund, $status, $refund['payment_intent'], array_values($moves), match (true) {
            $moves === [] && $status !== 'succeeded' => null,
            strtolower((string) ($refund['currency'] ?? '')) !== 'usd' => self::NOT_USD,
            $left === null => self::NO_MOVEMENT,
            in_array($status, self::OVER, true) && $back === null => self::NOT_RETURNED,
            default => null,
        });
    }

    /**
     * A dispute, the same way. Its movements list the disputed amount and
     * Stripe's fee apart. An inquiry (a warning_… status) moves nothing.
     */
    private static function dispute(array $dispute, string $payment): array
    {
        $status = (string) ($dispute['status'] ?? '');
        $moves = collect($dispute['balance_transactions'] ?? [])->map(fn ($b) => ['id' => self::movementId($b), 'type' => $b['amount'] < 0 ? StripeMovement::TYPE_DISPUTE : StripeMovement::TYPE_DISPUTE_RETURNED,
            'cents' => (int) $b['amount'], 'fee' => max(0, (int) ($b['fee'] ?? 0)), 'at' => $b['created'] ?? null, 'currency' => strtolower((string) ($b['currency'] ?? ''))])
            ->sortBy([['cents', 'asc']])->reject(fn ($m) => $m['cents'] === 0)->values();
        $inquiry = StripeChange::isInquiry($status);

        return self::change(StripeChange::KIND_DISPUTE, $dispute, $status, $payment, $moves->all(), match (true) {
            strtolower((string) ($dispute['currency'] ?? '')) !== 'usd' || $moves->contains(fn ($m) => $m['currency'] !== 'usd') => self::NOT_USD,
            $moves->isEmpty() => $inquiry ? null : self::NO_MOVEMENT,
            $moves->sum('cents') > 0 => self::MORE_RETURNED,
            default => null,
        }, $dispute['reason'] ?? null);
    }

    private static function change(string $kind, array $object, string $status, string $payment, array $moves, ?string $problem, ?string $reason = null): array
    {
        return ['kind' => $kind, 'id' => $object['id'], 'amount' => (int) $object['amount'], 'currency' => strtolower((string) ($object['currency'] ?? '')), 'status' => $status,
            'created' => $object['created'] ?? null, 'payment' => $payment, 'is_about' => $object['payment_intent'] ?? null, 'moves' => $moves, 'problem' => $problem, 'reason' => $reason];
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
     * @param  ?User  $by  the platform admin, only when a person records it
     * @return array{outcomes: list<string>, check: bool} check: run the full solvency check after the commit
     */
    public function record(array $read, string $via = StripeMovement::VIA_WEBHOOK, ?User $by = null): array
    {
        $target = ($read['purchase'] ?? $read['fee'])->refresh();
        $paid = $target instanceof CreditPurchase ? $target->isStripe() : $target->isPaid();

        if ($paid ? $target->stripe_payment_intent_id !== $read['payment'] : ! $target->isPending()) {
            // Its credits were never given (a cancelled purchase, or a second payment), so there is nothing to take back.
            return ['outcomes' => ['ignored: a refund of '.$read['payment'].', a payment Local Goods never credited (see reconciliation)'], 'check' => false];
        }

        $out = ['outcomes' => [], 'check' => false];
        foreach ($read['changes'] as $change) {
            $this->one($target, $paid, $change, $read['read_at_ms'], $via, $by, $out);
        }

        return $out;
    }

    /** @param  array<string, mixed>  $now  from refund() or dispute() */
    private function one(CreditPurchase|BidProgramFeePayment $target, bool $paid, array $now, int $readAt, string $via, ?User $by, array &$out): void
    {
        ['kind' => $kind, 'id' => $id, 'status' => $status, 'problem' => $problem] = $now;
        $name = ($kind === StripeChange::KIND_DISPUTE ? 'dispute ' : 'refund ').$id;
        $change = StripeChange::where('stripe_id', $id)->first();
        $inquiry = $kind === StripeChange::KIND_DISPUTE && $now['moves'] === [] && $problem === null;

        if ($now['moves'] === [] && $problem === null && ! $inquiry) {
            $out['outcomes'][] = $name.' is '.str_replace('_', ' ', $status).'; Stripe has moved no money for it';

            return;
        }

        $booked = $change?->movements()->pluck('balance_transaction_id')->all() ?? [];
        $new = array_values(array_filter($now['moves'], fn ($m) => ! in_array($m['id'], $booked, true)));
        if ($problem === null && $paid && $new !== [] && self::goneCents($target, $kind) - array_sum(array_column($new, 'cents')) > self::paidCents($target)) {
            // Stripe never refunds, or takes for disputes, more than was paid. A refund and a dispute together can come to more: see take().
            $problem = self::MORE_THAN_PAID;
        }
        $state = match (true) {
            // An inquiry is a question from the bank: no money has moved, so a person only needs to know about it.
            $problem !== null || $inquiry => StripeChange::STATE_FLAGGED,
            ! $paid => StripeChange::STATE_WAITING,
            default => StripeChange::STATE_RECORDED,
        };

        // An older look at Stripe never overwrites what a newer one saw. The movements below are safe in any order.
        $change ??= new StripeChange(['kind' => $kind, 'stripe_id' => $id]);
        if (! $change->exists || $readAt >= $change->read_at_ms) {
            $change->fill([
                'stripe_parent_id' => $now['payment'],
                $target instanceof CreditPurchase ? 'credit_purchase_id' : 'bid_program_fee_payment_id' => $target->id,
                'amount_cents' => $now['amount'], 'currency' => $now['currency'], 'status' => $status,
                'reason' => $problem ?? $now['reason'], 'state' => $state, 'read_at_ms' => $readAt,
                'stripe_created_at' => $now['created'] === null ? null : Carbon::createFromTimestamp($now['created']),
            ])->save();
        }

        if ($problem !== null) {
            Log::critical('Money Stripe moved without the app is not in the ledger as Stripe shows it; a person must check', ['change' => $id, 'payment' => $now['payment'], 'why' => $problem]);
            $out['outcomes'][] = 'flagged, not recorded: '.$name.' ('.$problem.')';
            $out['check'] = true;

            return;
        }
        if ($inquiry) {
            $out['outcomes'][] = $name.' is an inquiry ('.str_replace('_', ' ', $status).'); no money has moved';

            return;
        }
        if (! $paid) {
            $out['outcomes'][] = $name.' is waiting for its payment '.$now['payment'].' to be recorded';

            return;
        }

        foreach ($new as $move) {
            $movement = $change->movements()->create(['balance_transaction_id' => $move['id'], 'type' => $move['type'], 'amount_cents' => $move['cents'], 'fee_cents' => $move['fee'],
                'occurred_at' => $move['at'] === null ? now() : Carbon::createFromTimestamp($move['at']), 'recorded_via' => $via, 'recorded_by_user_id' => $by?->id]);
            $movement->setRelation('change', $change);
            $move['cents'] < 0 ? $this->take($target, $movement, $out) : $this->giveBack($movement, $out);
        }
        if ($new !== []) {
            $out['check'] = true;
        } else {
            $out['outcomes'][] = ($kind === StripeChange::KIND_DISPUTE ? 'dispute' : 'dashboard refund').' already recorded: '.$id
                .($kind === StripeChange::KIND_DISPUTE ? ', '.str_replace('_', ' ', $status) : '');
        }
    }

    /** Stripe took the money: credits first, then the fee, each only as far as there is something to take. */
    private function take(CreditPurchase|BidProgramFeePayment $target, StripeMovement $movement, array &$out): void
    {
        $cents = -$movement->amount_cents;
        [$creditPart, $feePart] = $target instanceof CreditPurchase ? self::split($target, $cents, $movement->id) : [0, $cents];

        // Never from credits Stripe has no money for: what it took is real, so that part is a shortfall.
        $credits = $target instanceof CreditPurchase ? min($creditPart, max(0, $target->employer->balanceCents()), max(0, StripeCredits::leftCents($target->employer_id))) : 0;
        $fees = min($feePart, $this->sweeps->stripeEarnedAvailable());
        $this->ledger->recordStripePaymentMovement($movement, $credits, $fees);

        $short = $cents - $credits - $fees;
        $out['outcomes'][] = ($movement->type === StripeMovement::TYPE_DISPUTE ? 'dispute' : 'dashboard refund').' recorded: '.$movement->change->stripe_id.' '.Money::format($cents)
            .($short > 0 ? ', '.Money::format($short).' of it an open shortfall' : '');
        if ($short > 0) {
            Log::critical('Money Stripe took back left a shortfall; a platform admin must settle it', ['change' => $movement->change->stripe_id, 'short_cents' => $short]);
        }
    }

    /** The refund failed, or the dispute was won, so Stripe put the money back. */
    private function giveBack(StripeMovement $movement, array &$out): void
    {
        $cents = $movement->amount_cents;
        $was = OpenShortfalls::of($movement->stripe_change_id);
        // As it was before this money came back.
        $left = $cents - min($cents, $was['open'] + $cents);
        $repaid = min($left, $was['covered']);
        $credits = min($left - $repaid, $was['credits']);
        $fees = min($left - $repaid - $credits, $was['fees']);
        $this->ledger->recordStripePaymentMovement($movement, $credits, $fees, $repaid);

        $out['outcomes'][] = ($movement->type === StripeMovement::TYPE_DISPUTE_RETURNED ? 'dispute won: ' : 'dashboard refund failed: ').$movement->change->stripe_id.' '.Money::format($cents)
            .' is back, '.Money::format($credits).' of it as credits';
    }

    /**
     * Which part of the money taken is credits and which is the fee: credits
     * first, up to what this purchase has not given back yet, then the fee.
     * What is over is neither: a refund and a dispute of the same payment can
     * come to more than was paid, and the employer never gives back more than
     * that. The rest is an open shortfall Local Goods can only cover.
     *
     * @return array{0: int, 1: int}
     */
    private static function split(CreditPurchase $purchase, int $cents, int $movementId): array
    {
        $gone = self::goneCents($purchase, except: $movementId);
        $feeTaken = -(int) CreditLedgerEntry::where('credit_purchase_id', $purchase->id)
            ->whereIn('type', [CreditLedgerEntry::TYPE_STRIPE_FEES_TAKEN, CreditLedgerEntry::TYPE_STRIPE_FEES_RETURNED])->sum('amount_cents');
        $cents = min($cents, self::stillTakeable($purchase));
        $fees = min(max(0, $purchase->feeCents() - $feeTaken), $cents - min($cents, max(0, $purchase->amount_cents - $gone)));

        return [$cents - $fees, $fees];
    }

    /**
     * What this purchase can still give back: all that was paid, less the
     * credits and fees already taken or collected for it, and less refunds
     * the app made or holds credits for. Never below zero.
     */
    public static function stillTakeable(CreditPurchase $purchase): int
    {
        $taken = -(int) CreditLedgerEntry::where('credit_purchase_id', $purchase->id)->whereIn('type', [
            CreditLedgerEntry::TYPE_STRIPE_CREDITS_TAKEN, CreditLedgerEntry::TYPE_STRIPE_CREDITS_RETURNED, CreditLedgerEntry::TYPE_SHORTFALL_COLLECTED,
            CreditLedgerEntry::TYPE_STRIPE_FEES_TAKEN, CreditLedgerEntry::TYPE_STRIPE_FEES_RETURNED])->sum('amount_cents');

        return max(0, $purchase->totalCents() - $taken - $purchase->refundedCents());
    }

    private static function paidCents(CreditPurchase|BidProgramFeePayment $target): int
    {
        return $target instanceof CreditPurchase ? $target->totalCents() : $target->amount_cents;
    }

    /** What has already left this payment: money booked here (of one kind, or all), and refunds the app made that Stripe has. */
    private static function goneCents(CreditPurchase|BidProgramFeePayment $target, ?string $kind = null, ?int $except = null): int
    {
        $gone = -(int) StripeMovement::whereIn('type', StripeMovement::PAYMENT_TYPES)->when($except !== null, fn ($q) => $q->whereKeyNot($except))
            ->whereHas('change', fn ($q) => $q->where($target instanceof CreditPurchase ? 'credit_purchase_id' : 'bid_program_fee_payment_id', $target->id)
                ->when($kind !== null, fn ($k) => $k->where('kind', $kind)))->sum('amount_cents');
        if ($target instanceof BidProgramFeePayment || $kind === StripeChange::KIND_DISPUTE) {
            return $gone;
        }

        return $gone + (int) CorrectionAction::where('credit_purchase_id', $target->id)->where('kind', CorrectionAction::KIND_CARD_REFUND)
            ->where(fn ($q) => $q->where('status', CorrectionAction::STATUS_SUCCEEDED)
                ->orWhere(fn ($p) => $p->where('status', CorrectionAction::STATUS_PROCESSING)->whereNotNull('stripe_id')))->sum('amount_cents');
    }

    public static function waiting(string $payment)
    {
        return StripeChange::whereIn('kind', [StripeChange::KIND_REFUND, StripeChange::KIND_DISPUTE])->where('state', StripeChange::STATE_WAITING)->where('stripe_parent_id', $payment)->orderBy('id');
    }

    /** Stripe sends an id, or the whole object when expanded. */
    public static function movementId(mixed $id): ?string
    {
        $id = is_array($id) ? ($id['id'] ?? null) : $id;

        return is_string($id) && $id !== '' ? $id : null;
    }
}
