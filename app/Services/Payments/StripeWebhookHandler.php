<?php

namespace App\Services\Payments;

use App\Models\BidProgramFeePayment;
use App\Models\CreditPurchase;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\StripeEvent;
use App\Models\StripeMovement;
use App\Services\Corrections\CorrectionProcessor;
use App\Services\CreditLedger;
use App\Services\Solvency\SolvencyGuard;
use App\Support\StripeEnvironment;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Handles a Stripe event whose signature StripeWebhookController has
 * already verified. Every event is handled at most once: its id goes into
 * stripe_events in the same transaction as its changes, so a replay (or
 * Stripe retrying) finds it there and changes nothing. Each handler is
 * also guarded by state (only a pending purchase can be paid, only a sent
 * transfer reversed), so even a new event about old news writes nothing.
 * Transfers are sent after the transaction, never inside it.
 *
 * A transfer reversed or a payment refunded in the Stripe Dashboard, or a dispute (ADR 0051), is read from Stripe
 * first, before the transaction. If Stripe can't be read, handle() throws
 * StripeGatewayException with nothing saved, and Stripe is asked to send the
 * event again.
 *
 * Only an event whose own id is saved counts as already handled. If something
 * else in it clashes with a saved record, it is tried once more at once (the
 * other request may just have finished), then handle() throws
 * StripeMessageClash with nothing saved (ADR 0057).
 *
 * Events about an object tagged for another environment (local and
 * production can share one Stripe sandbox) are answered and ignored before
 * anything is written. Untagged objects (made before tagging) go through,
 * since each handler only finds records by this database's own ids.
 */
class StripeWebhookHandler
{
    private const REFUND_EVENTS = ['refund.created', 'refund.updated', 'refund.failed'];

    private const DISPUTE_EVENTS = ['charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.funds_withdrawn', 'charge.dispute.funds_reinstated', 'charge.dispute.closed'];

    public function __construct(
        private CreditLedger $ledger,
        private StripeOnboarding $onboarding,
        private MerchantPayouts $payouts,
        private CorrectionProcessor $corrections,
        private BidProgramFees $bidFees,
        private OperatingSweeps $sweeps,
        private SolvencyGuard $solvency,
        private TransferReversals $reversals,
        private CardPaymentChanges $payments,
    ) {}

    /** @return string a short outcome, for the log and stripe_events */
    public function handle(array $event): string
    {
        return $this->attempt($event) ?? $this->attempt($event)
            ?? throw new StripeMessageClash('A message from Stripe clashes with a saved record, so nothing was saved.');
    }

    /** Null when something other than the event's id clashed: nothing was saved. */
    private function attempt(array $event): ?string
    {
        $after = null;

        if (StripeEnvironment::of($event['data']['object']['metadata'] ?? null) === StripeEnvironment::OTHER) {
            Log::info('Stripe webhook ignored: other environment', ['event' => $event['id'], 'type' => $event['type']]);

            return 'ignored: other environment';
        }

        if (in_array($event['type'], self::REFUND_EVENTS, true)) {
            $event['data']['object'] = $this->corrections->currentRefund($event['data']['object'] ?? []);
        }
        $read = $this->readFirst($event);

        $write = function () use ($event, $read, &$after) {
            return DB::transaction(function () use ($event, $read, &$after) {
                if ($read !== null) {
                    isset($read['changes']) ? $this->payments->lock($read) : $this->reversals->lock($read);
                }
                StripeEvent::create(['stripe_event_id' => $event['id'], 'type' => $event['type'], 'processed_at' => now()]);

                $outcome = $this->dispatch($event, $read, $after);
                StripeEvent::where('stripe_event_id', $event['id'])->update(['outcome' => Str::limit($outcome, 250)]);

                return $outcome;
            });
        };

        try {
            // A refund that gives back a fee must not run beside a sweep of the same money.
            $outcome = isset($read['changes']) && CardPaymentChanges::touchesFees($read) ? OperatingSweeps::exclusively($write) : $write();
        } catch (UniqueConstraintViolationException) {
            if (StripeEvent::where('stripe_event_id', $event['id'])->exists()) {
                return 'duplicate: already handled, nothing changed';
            }
            Log::warning('Stripe webhook clashed with a saved record', ['event' => $event['id'], 'type' => $event['type']]);

            return null;
        } catch (LockTimeoutException $e) {
            throw new StripeGatewayException('A sweep is running, so nothing was recorded.', definite: false);
        }

        if ($after !== null) {
            $after();
        }

        Log::info('Stripe webhook handled', ['event' => $event['id'], 'type' => $event['type'], 'outcome' => $outcome]);

        return $outcome;
    }

    /** What a Dashboard reversal or refund needs from Stripe before the transaction; null for every other event, and for one already handled. */
    private function readFirst(array $event): ?array
    {
        $object = $event['data']['object'] ?? [];
        if (! in_array($event['type'], ['transfer.reversed', 'payment_intent.succeeded', ...self::REFUND_EVENTS, ...self::DISPUTE_EVENTS], true)
            || StripeEvent::where('stripe_event_id', $event['id'])->exists()) {
            return null;
        }

        return match (true) {
            in_array($event['type'], self::DISPUTE_EVENTS, true) => $this->payments->readDispute($object),
            $event['type'] === 'transfer.reversed' => $this->isKnownDouble($object) ? null : $this->reversals->read($object),
            $event['type'] === 'payment_intent.succeeded' => $this->payments->readWaiting($object),
            default => $this->payments->read($object),
        };
    }

    private function dispatch(array $event, ?array $read, ?callable &$after): string
    {
        $object = $event['data']['object'] ?? [];
        $at = isset($event['created']) ? Carbon::createFromTimestamp($event['created']) : now();

        return match ($event['type']) {
            'payment_intent.succeeded' => $this->paidThenWhatWaited($object, $at, $read, $after),
            'payment_intent.payment_failed' => $this->paymentFailed($object),
            'checkout.session.expired' => $this->checkoutExpired($object),
            'account.updated' => $this->accountUpdated($object, $after),
            'transfer.created' => $this->transferCreated($object, $at, $after),
            'transfer.reversed' => $this->transferReversed($object, $at, $read, $after),
            'refund.created', 'refund.updated', 'refund.failed' => $this->corrections->confirmRefund($object, $at)
                ?? ($read === null ? 'ignored: not a Local Goods refund' : $this->cardPaymentChanges($read, StripeMovement::VIA_WEBHOOK, $after)),
            'charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.funds_withdrawn', 'charge.dispute.funds_reinstated', 'charge.dispute.closed' => $read === null
                ? 'ignored: not a Local Goods payment' : $this->cardPaymentChanges($read, StripeMovement::VIA_WEBHOOK, $after),
            default => 'ignored: not an event Local Goods uses',
        };
    }

    /** The payment, any refund or dispute that came before it, and after the commit the sales waiting for Stripe money. */
    private function paidThenWhatWaited(array $pi, Carbon $at, ?array $read, ?callable &$after): string
    {
        $check = null;
        $outcome = $this->paymentSucceeded($pi, $at).$this->changesThatWaited($pi, $read, $check);
        $employerId = $this->purchaseFor($pi)?->employer_id;

        $after = function () use ($check, $employerId) {
            if ($check !== null) {
                $check();
            }
            if ($employerId !== null) {
                $this->payouts->sendWaitingFor($employerId);
            }
        };

        return $outcome;
    }

    /** Refunds made in the Stripe Dashboard, or disputes (ADR 0051), as Stripe had them just before this transaction. */
    private function cardPaymentChanges(array $read, string $via, ?callable &$after): string
    {
        $done = $this->payments->record($read, $via);
        if ($done['check']) {
            $after = fn () => $this->solvency->recordFullCheck('a refund or dispute of '.$read['payment'].' in Stripe');
        }

        return implode('; ', $done['outcomes']) ?: 'ignored: Stripe has no dashboard refund of '.$read['payment'];
    }

    /** A refund or dispute whose event came before its payment's: booked with the payment, in the same transaction. */
    private function changesThatWaited(array $pi, ?array $read, ?callable &$after): string
    {
        if (CardPaymentChanges::waiting((string) ($pi['id'] ?? ''))->doesntExist()) {
            return '';
        }
        if ($read === null) {
            // It was saved after we looked and before our lock. Nothing here is kept; Stripe sends the event again and we read it then.
            throw new StripeGatewayException('A refund or dispute of this payment arrived at the same moment.', definite: false);
        }
        $outcome = $this->cardPaymentChanges($read, StripeMovement::VIA_PAYMENT, $after);
        if (CardPaymentChanges::waiting($pi['id'])->exists()) {
            // Another one was saved after we looked: the same.
            throw new StripeGatewayException('A refund or dispute of this payment arrived at the same moment.', definite: false);
        }

        return '; '.$outcome;
    }

    private function purchaseFor(array $paymentIntent): ?CreditPurchase
    {
        $token = $paymentIntent['metadata']['lg_purchase_token'] ?? null;

        return $token ? CreditPurchase::where('payment_token', $token)->first() : null;
    }

    /** The BID program fee payment (ADR 0044) a PaymentIntent is for, by its current token. */
    private function bidFeeFor(array $object): ?BidProgramFeePayment
    {
        $token = $object['metadata']['lg_bid_fee_token'] ?? null;

        return is_string($token) && $token !== '' ? BidProgramFeePayment::where('payment_token', $token)->first() : null;
    }

    private function paymentSucceeded(array $pi, Carbon $at): string
    {
        if (isset($pi['metadata']['lg_bid_fee_token'])) {
            return $this->bidFeePaid($pi, $at);
        }

        $purchase = $this->purchaseFor($pi);

        if ($purchase === null) {
            return 'ignored: not a Local Goods purchase';
        }

        if (($pi['status'] ?? null) !== 'succeeded') {
            return 'ignored: payment not succeeded';
        }

        $charge = is_array($pi['latest_charge'] ?? null) ? $pi['latest_charge']['id'] : ($pi['latest_charge'] ?? null);

        try {
            $paid = $this->ledger->markPurchasePaidByStripe($purchase, $pi['id'], $charge, (int) ($pi['amount_received'] ?? $pi['amount']), (string) $pi['currency'], $at);
        } catch (InvalidArgumentException $e) {
            Log::warning('Stripe payment refused', ['purchase' => $purchase->reference, 'payment_intent' => $pi['id']]);

            return 'refused: '.$e->getMessage();
        }

        if (! $paid && $purchase->isCancelled()) {
            Log::warning('Stripe payment for a cancelled purchase', ['purchase' => $purchase->reference, 'payment_intent' => $pi['id']]);

            return 'refused: '.$purchase->reference.' was cancelled, so '.$pi['id'].' is not credited (see reconciliation)';
        }

        return $paid
            ? 'paid: '.$purchase->reference
            : ($purchase->stripe_payment_intent_id === $pi['id']
                ? 'already paid: '.$purchase->reference
                : 'already paid by another payment: '.$pi['id'].' not credited (see reconciliation)');
    }

    /**
     * The BID program fee (ADR 0044): recorded only for the row's current
     * token, with amount, currency and metadata matching; otherwise nothing is
     * written and reconciliation shows the payment as one Local Goods has no
     * record of.
     */
    private function bidFeePaid(array $pi, Carbon $at): string
    {
        $payment = $this->bidFeeFor($pi);

        if ($payment === null) {
            Log::warning('Stripe payment for an unknown BID program fee token', ['payment_intent' => $pi['id'] ?? null]);

            return 'ignored: not a current BID program fee payment (see reconciliation)';
        }

        if (($pi['status'] ?? null) !== 'succeeded') {
            return 'ignored: payment not succeeded';
        }

        try {
            $paid = $this->bidFees->markPaidByStripe($payment, $pi, $at);
        } catch (InvalidArgumentException $e) {
            Log::warning('Stripe BID program fee payment refused', ['bid_fee_payment' => $payment->id, 'payment_intent' => $pi['id'] ?? null]);

            return 'refused: '.$e->getMessage();
        }

        return $paid
            ? 'paid: BID program fee #'.$payment->id
            : ($payment->stripe_payment_intent_id === $pi['id']
                ? 'already paid: BID program fee #'.$payment->id
                : 'already paid by another payment: '.$pi['id'].' not recorded (see reconciliation)');
    }

    private function paymentFailed(array $pi): string
    {
        if (isset($pi['metadata']['lg_bid_fee_token'])) {
            $payment = $this->bidFeeFor($pi);
            if ($payment === null || ! $payment->isPending()) {
                return 'ignored: no pending BID program fee payment';
            }
            $payment->forceFill(['payment_error' => Str::limit((string) ($pi['last_payment_error']['message'] ?? 'The card payment failed.'), 250)])->save();

            return 'payment failed: BID program fee #'.$payment->id.' stays due';
        }

        $purchase = $this->purchaseFor($pi);

        if ($purchase === null || ! $purchase->isPending()) {
            return 'ignored: no pending Local Goods purchase';
        }

        $purchase->update(['payment_error' => Str::limit((string) ($pi['last_payment_error']['message'] ?? 'The card payment failed.'), 250)]);

        return 'payment failed: '.$purchase->reference.' stays pending';
    }

    private function checkoutExpired(array $session): string
    {
        $fee = BidProgramFeePayment::where('stripe_checkout_session_id', $session['id'] ?? '')->first();
        if ($fee !== null) {
            if (! $fee->isPending()) {
                return 'ignored: BID program fee #'.$fee->id.' is not pending';
            }
            // A fresh token, so the next "Pay this year's program fee" opens a new Checkout. The year stays due.
            $fee->forceFill(['payment_token' => (string) Str::uuid(), 'stripe_checkout_session_id' => null])->save();

            return 'checkout expired: BID program fee #'.$fee->id.' stays due';
        }

        $purchase = CreditPurchase::where('stripe_checkout_session_id', $session['id'] ?? '')->first();

        if ($purchase === null || ! $purchase->isPending()) {
            return 'ignored: no pending Local Goods purchase';
        }

        // A fresh token, so the next "Pay with Stripe" opens a new Checkout.
        $purchase->update(['payment_token' => (string) Str::uuid(), 'stripe_checkout_session_id' => null]);

        return 'checkout expired: '.$purchase->reference.' stays pending';
    }

    private function accountUpdated(array $account, ?callable &$after): string
    {
        $merchant = Merchant::where('stripe_account_id', $account['id'] ?? '')->first();

        if ($merchant === null) {
            return 'ignored: not a Local Goods merchant';
        }

        $justOnboarded = $this->onboarding->apply($merchant, $account);

        if ($merchant->isStripeOnboarded()) {
            $after = fn () => $this->payouts->sendSafely($merchant);
        }

        return $justOnboarded ? 'onboarded: '.$merchant->name : 'account synced: '.$merchant->name;
    }

    private function transferCreated(array $transfer, Carbon $at, ?callable &$after): string
    {
        $swept = $this->sweeps->confirm($transfer, $at);
        if ($swept !== null) {
            return match ($swept) {
                'recorded' => 'sweep recorded from webhook: '.$transfer['id'],
                'already' => 'sweep already recorded: '.$transfer['id'],
                'double' => $this->doubleTransfer($transfer['id'], $after),
            };
        }

        $payout = $this->reversals->payoutFor($transfer);

        if ($payout === null) {
            return 'ignored: not a Local Goods transfer';
        }

        // Normally already recorded when Stripe answered; this catches a
        // transfer whose answer we never got (a timeout).
        $recorded = $this->ledger->recordStripeTransfer($payout, $transfer['id'], $at);
        // A merchant adjustment waiting on this row is done (ADR 0028).
        $this->corrections->payoutSent($payout->refresh(), $at);

        if (! $recorded && $payout->stripe_transfer_id !== $transfer['id']) {
            return $this->doubleTransfer($transfer['id'], $after);
        }

        return $recorded
            ? 'transfer recorded from webhook: '.$transfer['id']
            : 'transfer already recorded: '.$transfer['id'];
    }

    /** A second transfer for money already sent (ADR 0048): never in the ledger; logged, and the solvency check fails until it is reversed. */
    private function doubleTransfer(string $id, ?callable &$after): string
    {
        Log::critical('Stripe made a second transfer for money already sent; a person must check', ['transfer' => $id]);
        $after = fn () => $this->solvency->recordFullCheck('second transfer '.$id);

        return StripeEvent::DOUBLE.$id;
    }

    /**
     * Refund reversals Local Goods made (ADR 0028) are recorded first, each
     * once, from the event, exactly as before ADR 0051. Every other reversal
     * was made in the Stripe Dashboard: TransferReversals books it, once and
     * for exactly its amount, from what $read says Stripe has.
     */
    private function transferReversed(array $transfer, Carbon $at, ?array $read, ?callable &$after): string
    {
        // Undoing a second transfer (ADR 0048) puts Stripe back in step with the ledger, so the ledger doesn't change.
        if ($this->isKnownDouble($transfer)) {
            return $this->doubleTransferReversed($transfer);
        }

        // A reversal proves the transfer was made. If its answer and its transfer.created are still on their way, record it first.
        $sentAt = isset($transfer['created']) ? Carbon::createFromTimestamp($transfer['created']) : $at;
        $swept = $this->sweeps->confirm($transfer, $sentAt);
        $record = $swept !== null ? $this->reversals->sweepFor($transfer) : $this->reversals->payoutFor($transfer);

        if ($record === null) {
            return 'ignored: not a Local Goods transfer';
        }
        if ($record instanceof MerchantPayout && $this->ledger->recordStripeTransfer($record, $transfer['id'], $sentAt)) {
            $this->corrections->payoutSent($record->refresh(), $sentAt);
        }
        if ($swept === 'double' || $record->stripe_transfer_id !== $transfer['id']) {
            return $this->doubleTransferReversed($transfer);
        }

        $outcomes = [];
        foreach ($record instanceof MerchantPayout ? ($transfer['reversals']['data'] ?? []) : [] as $reversal) {
            if (($outcome = $this->corrections->confirmReversal($reversal, $at)) !== null) {
                $outcomes[] = $outcome;
            }
        }

        if ($read !== null) {
            $dashboard = $this->reversals->record($record->refresh(), $read, $at);
            array_push($outcomes, ...$dashboard['outcomes']);
            if ($dashboard['flagged']) {
                $after = fn () => $this->solvency->recordFullCheck('a reversal of '.$transfer['id'].' that could not be booked');
            }
        }

        return implode('; ', $outcomes) ?: 'ignored: Stripe has no reversal of '.$transfer['id'].' to record';
    }

    private function isKnownDouble(array $transfer): bool
    {
        return StripeEvent::where('type', 'transfer.created')->where('outcome', StripeEvent::DOUBLE.($transfer['id'] ?? '-'))->exists();
    }

    private function doubleTransferReversed(array $transfer): string
    {
        return ($transfer['reversed'] ?? false)
            ? $this->doubleReversed($transfer['id'])
            : 'part of a second transfer reversed: '.$transfer['id'];
    }

    private function doubleReversed(string $id): string
    {
        $this->sweeps->extraTransferReversed($id);

        return StripeEvent::DOUBLE_REVERSED.$id;
    }
}
