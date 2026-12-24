<?php

namespace App\Services\Corrections;

use App\Models\Correction;
use App\Models\CorrectionAction;
use App\Models\MerchantPayout;
use App\Services\CreditLedger;
use App\Services\Payments\MerchantPayouts;
use App\Services\Payments\StripeGateway;
use App\Services\Payments\StripeGatewayException;
use App\Services\Payments\StripeSendKey;
use App\Services\Solvency\SolvencyGuard;
use App\Support\Money;
use App\Support\StripeEnvironment;
use App\Support\StripeMode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Sends a correction's Stripe actions (ADR 0028), after the approval has
 * committed, never inside it: a Stripe outage must not undo a decision.
 * Nothing here throws; a refusal is written on the action and the
 * correction (failed, shown in plain English, retried safely).
 *
 * Stripe's reply only records the Stripe id. The ledger lines are written
 * when Stripe's signed webhook confirms (confirmReversal, confirmRefund),
 * the same rule as Stripe-paid purchases, in the webhook's transaction.
 */
class CorrectionProcessor
{
    public function __construct(private StripeGateway $stripe, private CreditLedger $ledger, private MerchantPayouts $payouts, private SolvencyGuard $solvency) {}

    /**
     * One key per action and attempt: this server, the correction, the
     * action, when it was made, and how many times Stripe clearly refused it.
     * An unclear answer is retried with the same key, after asking Stripe
     * what it has (StripeSendKey, ADR 0048).
     */
    public static function idempotencyKey(CorrectionAction $action): string
    {
        return 'lg-correction-'.StripeEnvironment::instance().'-c'.$action->correction_id.'-a'.$action->id
            .'-'.$action->created_at->getTimestamp().'-'.$action->attempts;
    }

    public function run(Correction $correction): void
    {
        // Like MerchantPayouts::send: with Stripe test mode off on this server, Stripe steps wait (nothing is lost).
        if (! StripeMode::active()) {
            $correction->actions()->whereIn('status', [CorrectionAction::STATUS_PENDING, CorrectionAction::STATUS_FAILED])
                ->where('kind', '!=', CorrectionAction::KIND_SIMULATED)
                ->update(['failure_reason' => 'Stripe test mode is off on this server, so this has not been sent to Stripe yet.']);
            self::syncStatus($correction);

            return;
        }

        foreach ($correction->actions()->whereIn('status', [CorrectionAction::STATUS_PENDING, CorrectionAction::STATUS_PROCESSING, CorrectionAction::STATUS_FAILED])->get() as $action) {
            if ($action->kind === CorrectionAction::KIND_SIMULATED) {
                continue;
            }

            try {
                $action->kind === CorrectionAction::KIND_ADJUSTMENT_TRANSFER ? $this->sendOwedPayout($action) : $this->send($action);
            } catch (Throwable $e) {
                Log::error('Correction step failed; nothing was recorded', ['correction' => $correction->id, 'action' => $action->id, 'type' => class_basename($e)]);
                $this->fail($action, 'Local Goods could not finish this step. Nothing was recorded; retry it.', definite: false);
            }
        }

        self::syncStatus($correction);
    }

    private function send(CorrectionAction $action): void
    {
        $was = $this->claim($action);
        if ($was === null) {
            return;
        }

        // Tried before: what does Stripe already have for this step (ADR 0048)?
        if ($was['key'] !== null) {
            try {
                $made = $this->alreadyAtStripe($action);
            } catch (StripeGatewayException $e) {
                $this->settle($action, ['status' => $was['status'], 'failure_reason' => 'Couldn\'t check with Stripe whether this was already sent, so nothing was sent. '.$e->getMessage()]);

                return;
            }

            if ($made !== null) {
                // The same as Stripe's answer: the webhook writes the ledger lines.
                $this->settle($action, ['stripe_id' => $made['id'], 'failure_reason' => null]);

                return;
            }

            // Clearly refused, and Stripe has nothing for it: the next attempt's key. An unclear answer keeps its own.
            if ($was['status'] === CorrectionAction::STATUS_FAILED && ($next = self::idempotencyKey($action)) !== $action->idempotency_key
                && ! $this->settle($action, ['idempotency_key' => $next])) {
                return;
            }
        }

        $action->refresh();
        $key = $action->idempotency_key;
        $metadata = ['lg_correction_key' => $key, 'lg_correction_id' => (string) $action->correction_id] + StripeEnvironment::tag();

        try {
            $made = match ($action->kind) {
                CorrectionAction::KIND_TRANSFER_REVERSAL => $this->stripe->reverseTransfer($action->payout->stripe_transfer_id, [
                    'amount' => $action->amount_cents,
                    'description' => 'Local Goods: refund on redemption #'.$action->correction->redemption_id.' (test mode)',
                    'metadata' => $metadata + ['lg_redemption_id' => (string) $action->correction->redemption_id],
                ], $key),
                // Credits only, never more than is left of the payment (CorrectionDecisions checked).
                CorrectionAction::KIND_CARD_REFUND => $this->stripe->createRefund([
                    'payment_intent' => $action->creditPurchase->stripe_payment_intent_id,
                    'amount' => $action->amount_cents,
                    'reason' => 'requested_by_customer',
                    'metadata' => $metadata + ['lg_purchase_reference' => $action->creditPurchase->reference],
                ], $key),
            };
        } catch (StripeGatewayException $e) {
            $this->fail($action, $e->getMessage(), $e->definite);

            return;
        }

        $this->settle($action, ['stripe_id' => $made['id'], 'failure_reason' => null]);
    }

    /**
     * Claims the action for this request, or null when there is nothing to
     * do: done, waiting for the webhook, being sent by another request now,
     * or its correction was closed. Returns how it was: a key means an
     * earlier attempt may have reached Stripe.
     *
     * @return array{status: string, key: ?string}|null
     */
    private function claim(CorrectionAction $action): ?array
    {
        $was = DB::transaction(function () use ($action) {
            $fresh = CorrectionAction::whereKey($action->id)->lockForUpdate()->first();
            // Closing releases the credits, so a correction closed meanwhile is never sent.
            $open = Correction::whereKey($action->correction_id)->lockForUpdate()->first()?->status;

            if ($fresh === null || ! in_array($open, [Correction::STATUS_APPROVED, Correction::STATUS_PROCESSING, Correction::STATUS_FAILED], true)
                || $fresh->status === CorrectionAction::STATUS_SUCCEEDED
                || ($fresh->status === CorrectionAction::STATUS_PROCESSING && ($fresh->stripe_id !== null || StripeSendKey::stillSending($fresh)))) {
                return null;
            }

            $was = ['status' => $fresh->status, 'key' => $fresh->idempotency_key];
            $fresh->forceFill(['status' => CorrectionAction::STATUS_PROCESSING, 'idempotency_key' => $fresh->idempotency_key ?? self::idempotencyKey($fresh),
                'stripe_id' => null, 'failure_reason' => null, 'updated_at' => now()])->save();

            return $was;
        });
        $action->refresh();

        return $was;
    }

    /** Writes this request's outcome, only if the action is still the one it claimed: the webhook may have finished it. */
    private function settle(CorrectionAction $action, array $outcome): bool
    {
        return CorrectionAction::whereKey($action->id)->where('status', CorrectionAction::STATUS_PROCESSING)
            ->where('idempotency_key', $action->idempotency_key)->update($outcome) === 1;
    }

    /** The refund or reversal Stripe already made for this action, under any attempt's key. One that failed moved no money. */
    private function alreadyAtStripe(CorrectionAction $action): ?array
    {
        $made = $action->kind === CorrectionAction::KIND_TRANSFER_REVERSAL
            ? $this->stripe->findReversals($action->payout->stripe_transfer_id)
            : $this->stripe->findRefunds($action->creditPurchase->stripe_payment_intent_id);

        return collect($made)
            ->filter(fn (array $o) => StripeSendKey::sameItem($o['metadata']['lg_correction_key'] ?? null, self::idempotencyKey($action)))
            ->reject(fn (array $o) => in_array($o['status'] ?? null, ['failed', 'canceled'], true))
            ->sortBy('created')->first();
    }

    /**
     * Before a failed correction is closed and its credits released: does
     * Stripe have any of its refunds after all? Then it isn't failed, and
     * the webhook finishes it. Throws a plain sentence when closing must wait.
     */
    public function refuseCloseIfStripeActed(Correction $correction): void
    {
        $tried = $correction->actions()->where('status', CorrectionAction::STATUS_FAILED)->whereNotNull('idempotency_key')
            ->whereIn('kind', [CorrectionAction::KIND_TRANSFER_REVERSAL, CorrectionAction::KIND_CARD_REFUND])->get();

        foreach ($tried as $action) {
            if (! StripeMode::active()) {
                throw new InvalidArgumentException('Stripe test mode is off on this server, so Local Goods can\'t check whether Stripe made this refund. Nothing was closed.');
            }

            try {
                $made = $this->alreadyAtStripe($action);
            } catch (StripeGatewayException $e) {
                throw new InvalidArgumentException('Couldn\'t check with Stripe whether this refund was made, so nothing was closed. Try again in a minute.', previous: $e);
            }

            if ($made !== null) {
                CorrectionAction::whereKey($action->id)->where('status', CorrectionAction::STATUS_FAILED)
                    ->update(['status' => CorrectionAction::STATUS_PROCESSING, 'stripe_id' => $made['id'], 'failure_reason' => null]);
                self::syncStatus($correction);

                throw new InvalidArgumentException('Stripe did make this refund ('.$made['id'].'), so it can\'t be closed. It completes when Stripe\'s webhook arrives.');
            }
        }
    }

    /**
     * A merchant adjustment: send its owed payout row through the existing
     * path (MerchantPayouts::send, the TransferGate, the row's own
     * idempotency key), then reflect what happened to the row.
     */
    private function sendOwedPayout(CorrectionAction $action): void
    {
        CorrectionAction::whereKey($action->id)->where('status', '!=', CorrectionAction::STATUS_SUCCEEDED)->update(['status' => CorrectionAction::STATUS_PROCESSING]);
        $this->payouts->send($action->payout->merchant);
        $payout = $action->payout->fresh();

        match ($payout->status) {
            MerchantPayout::STATUS_SENT => DB::transaction(fn () => $this->payoutSent($payout, now())),
            MerchantPayout::STATUS_OWED => $action->update(['failure_reason' => 'Waiting for the merchant to finish Stripe onboarding; it is sent as soon as they do.']),
            MerchantPayout::STATUS_FAILED => $action->update(['status' => CorrectionAction::STATUS_FAILED, 'failure_reason' => $payout->failure_reason]),
            default => $action->update(['failure_reason' => $payout->failure_reason ?? 'Sending; Stripe has not answered yet.']),
        };
    }

    /**
     * A payout row was sent (by a merchant adjustment, Retry, or the
     * transfer.created webhook): its adjustment action is done. The ledger
     * line is the payout's own (CreditLedger::recordStripeTransfer).
     */
    public function payoutSent(MerchantPayout $payout, Carbon $at): void
    {
        if ($payout->status !== MerchantPayout::STATUS_SENT) {
            return;
        }

        $actions = CorrectionAction::where('kind', CorrectionAction::KIND_ADJUSTMENT_TRANSFER)->where('merchant_payout_id', $payout->id)
            ->where('status', '!=', CorrectionAction::STATUS_SUCCEEDED)->get();

        foreach ($actions as $action) {
            $action->update(['status' => CorrectionAction::STATUS_SUCCEEDED, 'stripe_id' => $payout->stripe_transfer_id, 'completed_at' => $at, 'failure_reason' => null]);
            self::syncStatus($action->correction);
        }
    }

    /**
     * A clear refusal (Stripe made nothing: failed, and the next try may use a
     * new key) or no clear answer (still processing, same key). Never
     * overwrites an action the webhook finished or Stripe already accepted.
     */
    private function fail(CorrectionAction $action, string $message, bool $definite): void
    {
        $action->refresh();
        CorrectionAction::whereKey($action->id)->where('status', CorrectionAction::STATUS_PROCESSING)->whereNull('stripe_id')->update([
            'status' => $definite ? CorrectionAction::STATUS_FAILED : CorrectionAction::STATUS_PROCESSING,
            'attempts' => $action->attempts + ($definite ? 1 : 0),
            'failure_reason' => $message,
        ]);
    }

    /** The correction's status follows its actions: failed if any failed, otherwise processing until all succeed. */
    public static function syncStatus(Correction $correction): void
    {
        $correction->refresh();
        if (! in_array($correction->status, [Correction::STATUS_APPROVED, Correction::STATUS_PROCESSING, Correction::STATUS_FAILED], true)) {
            return;
        }

        $failed = $correction->actions()->where('status', CorrectionAction::STATUS_FAILED)->first();

        if ($failed !== null) {
            $correction->update(['status' => Correction::STATUS_FAILED, 'failure_reason' => $failed->failure_reason]);
        } elseif (! CorrectionDecisions::completeIfDone($correction)) {
            $correction->update(['status' => Correction::STATUS_PROCESSING,
                'failure_reason' => $correction->actions()->whereNotNull('failure_reason')->value('failure_reason')]);
        }
    }

    /** The action a refund or reversal belongs to: by its Stripe id or exact key, otherwise an earlier attempt of the same one. */
    private static function actionFor(string $kind, array $object): ?CorrectionAction
    {
        $key = $object['metadata']['lg_correction_key'] ?? null;

        return CorrectionAction::where('kind', $kind)->where(function ($q) use ($object, $key) {
            $q->where('stripe_id', $object['id'] ?? '-')->orWhere('idempotency_key', $key ?? '-');
            StripeSendKey::orWhereItem($q, $key);
        })->first();
    }

    /**
     * Before the webhook's transaction: news of a refund the app made whose
     * step has failed before. Stripe can deliver old news late, and "it
     * succeeded" from before the failure would complete it again, so Stripe
     * is asked how the refund stands now. Every other refund: as sent.
     *
     * @throws StripeGatewayException when Stripe can't be read
     */
    public function currentRefund(array $refund): array
    {
        $action = self::actionFor(CorrectionAction::KIND_CARD_REFUND, $refund);
        if ($action === null || $action->attempts === 0) {
            return $refund;
        }

        return collect($this->stripe->findRefunds($action->creditPurchase->stripe_payment_intent_id))->firstWhere('id', $refund['id'] ?? null) ?? $refund;
    }

    /**
     * A refund that had gone through failed later (ADR 0051): Stripe has the
     * money again, and the ledger says so. The credits are still held, so its
     * correction is open again for a platform admin to retry or close. One
     * already closed has nobody left to decide: its credits go straight back.
     */
    private function cameBack(CorrectionAction $action, string $refundId, Carbon $at): string
    {
        $correction = Correction::whereKey($action->correction_id)->lockForUpdate()->firstOrFail();
        $this->ledger->returnEmployerRefund($correction, $action->creditPurchase, $action->amount_cents, $refundId, $at);

        if ($correction->status === Correction::STATUS_CLOSED) {
            $this->ledger->releaseEmployerRefund($correction, $action->amount_cents, $at);
        } elseif ($correction->status === Correction::STATUS_COMPLETED) {
            $open = ['status' => Correction::STATUS_FAILED, 'completed_at' => null, 'failure_reason' => $action->failure_reason];
            try {
                // Its own savepoint: the employer may have asked for another refund since, and only one can hold the key.
                DB::transaction(fn () => $correction->update($open + ['open_key' => Correction::openKeyFor($correction->type, $correction->employer_id)]));
            } catch (UniqueConstraintViolationException) {
                $correction->refresh()->update($open);
            }
        } else {
            self::syncStatus($correction);
        }
        Log::critical('A card refund failed after it had gone through; a platform admin must retry or close it', ['correction' => $correction->id, 'refund' => $refundId]);
        $this->solvency->afterRecorded('a card refund that failed later '.$refundId);

        return 'card refund failed after it went through: '.$refundId;
    }

    /** Did Local Goods make this reversal, for a refund? Then confirmReversal books it, and nothing else ever does (ADR 0051). */
    public static function madeReversal(array $reversal): bool
    {
        return self::actionFor(CorrectionAction::KIND_TRANSFER_REVERSAL, $reversal) !== null;
    }

    /** Did the app make this card refund? Then confirmRefund books it, and nothing else ever does (ADR 0051). */
    public static function madeRefund(array $refund): bool
    {
        return self::actionFor(CorrectionAction::KIND_CARD_REFUND, $refund) !== null;
    }

    /** A second refund or reversal for an action already done (ADR 0048): never in the ledger; a person must check. */
    private static function alreadyDone(CorrectionAction $action, string $stripeId): ?string
    {
        if ($action->refresh()->stripe_id === $stripeId) {
            return null;
        }
        Log::critical('Stripe has a second refund for one correction step; a person must check', ['action' => $action->id, 'recorded' => $action->stripe_id, 'also' => $stripeId]);

        return 'double refund: '.$stripeId;
    }

    /**
     * Stripe's webhook confirmed a reversal for one of our actions (by its
     * key, or by the trr_ id we stored). Writes the refund's ledger lines
     * once: only an action not yet succeeded flips, and only when Stripe's
     * amount matches. Inside the webhook's transaction.
     */
    public function confirmReversal(array $reversal, Carbon $at): ?string
    {
        $action = self::actionFor(CorrectionAction::KIND_TRANSFER_REVERSAL, $reversal);

        if ($action === null) {
            return null;
        }

        if ((int) ($reversal['amount'] ?? 0) !== $action->amount_cents) {
            Log::warning('Stripe reversal amount does not match the correction', ['action' => $action->id, 'reversal' => $reversal['id'] ?? null]);

            return 'refused: reversal '.($reversal['id'] ?? '?').' is '.Money::format((int) ($reversal['amount'] ?? 0)).', the correction is '.Money::format($action->amount_cents);
        }

        $changed = CorrectionAction::whereKey($action->id)->where('status', '!=', CorrectionAction::STATUS_SUCCEEDED)
            ->update(['status' => CorrectionAction::STATUS_SUCCEEDED, 'stripe_id' => $reversal['id'], 'completed_at' => $at, 'failure_reason' => null]);

        if ($changed === 0) {
            return self::alreadyDone($action, $reversal['id']) ?? 'refund already recorded: '.$reversal['id'];
        }

        $correction = $action->correction;
        // The whole refund: the action is only the merchant's part, the refund less the fee share (ADR 0029).
        $this->ledger->refundRedemption($correction, $correction->amount_cents, $action->payout, $reversal['id'], $at);
        self::syncStatus($correction);
        $this->solvency->afterRecorded('a refund reversal of '.$reversal['id']);

        return 'refund recorded: '.$reversal['id'];
    }

    /**
     * Stripe's webhook about a card refund for one of our actions
     * (refund.created, refund.updated, refund.failed). In test mode Stripe
     * creates card refunds already succeeded, even on a payment whose funds
     * are still pending (trial of 2026-10-24), so refund.created usually
     * completes it. A succeeded refund writes its ledger line once; a failed
     * or cancelled one fails the action (the credits stay held: retry or
     * close), even after it succeeded (cameBack). Inside the webhook's transaction.
     */
    public function confirmRefund(array $refund, Carbon $at): ?string
    {
        $action = self::actionFor(CorrectionAction::KIND_CARD_REFUND, $refund);

        if ($action === null) {
            return null;
        }

        $status = (string) ($refund['status'] ?? '');

        if (in_array($status, ['failed', 'canceled'], true)) {
            // News about an earlier attempt that a newer one has replaced.
            if ($action->stripe_id !== $refund['id'] && ($action->status === CorrectionAction::STATUS_SUCCEEDED || $action->idempotency_key !== ($refund['metadata']['lg_correction_key'] ?? null))) {
                return 'ignored: an earlier attempt, '.$status.': '.$refund['id'];
            }

            $wentThrough = $action->status === CorrectionAction::STATUS_SUCCEEDED;
            $changed = CorrectionAction::whereKey($action->id)->where('status', $action->status)->where('status', '!=', CorrectionAction::STATUS_FAILED)->update([
                'status' => CorrectionAction::STATUS_FAILED, 'stripe_id' => $refund['id'], 'attempts' => $action->attempts + 1,
                'failure_reason' => 'Stripe says the card refund '.$status.($refund['failure_reason'] ?? null ? ' ('.str_replace('_', ' ', $refund['failure_reason']).')' : '').'. The credits stay held; retry or close it.',
            ]);
            if ($changed && $wentThrough) {
                return $this->cameBack($action->refresh(), $refund['id'], $at);
            }
            self::syncStatus($action->correction);

            return $changed ? 'card refund '.$status.': '.$refund['id'] : 'card refund failure already recorded: '.$refund['id'];
        }

        if ($status !== 'succeeded') {
            CorrectionAction::whereKey($action->id)->where('status', '!=', CorrectionAction::STATUS_SUCCEEDED)->update(['status' => CorrectionAction::STATUS_PROCESSING,
                'stripe_id' => $refund['id'], 'failure_reason' => 'Stripe shows the card refund as '.str_replace('_', ' ', $status).'; waiting for it to finish.']);

            return 'card refund '.$status.': '.$refund['id'];
        }

        if ((int) ($refund['amount'] ?? 0) !== $action->amount_cents) {
            Log::warning('Stripe refund amount does not match the correction', ['action' => $action->id, 'refund' => $refund['id'] ?? null]);

            return 'refused: refund '.$refund['id'].' is '.Money::format((int) ($refund['amount'] ?? 0)).', the correction is '.Money::format($action->amount_cents);
        }

        $changed = CorrectionAction::whereKey($action->id)->where('status', '!=', CorrectionAction::STATUS_SUCCEEDED)
            ->update(['status' => CorrectionAction::STATUS_SUCCEEDED, 'stripe_id' => $refund['id'], 'completed_at' => $at, 'failure_reason' => null]);

        if ($changed === 0) {
            return self::alreadyDone($action, $refund['id']) ?? 'card refund already recorded: '.$refund['id'];
        }

        $this->ledger->completeEmployerRefund($action->correction, $action->creditPurchase, $action->amount_cents, $refund['id'], $at);
        self::syncStatus($action->correction);
        $this->solvency->afterRecorded('a card refund '.$refund['id']);

        return 'card refund recorded: '.$refund['id'];
    }
}
