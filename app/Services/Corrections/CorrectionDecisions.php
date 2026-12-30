<?php

namespace App\Services\Corrections;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Correction;
use App\Models\CorrectionAction;
use App\Models\CreditPurchase;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\CreditLedger;
use App\Services\Payments\OpenShortfalls;
use App\Services\Sandbox\Sandbox;
use App\Services\Solvency\SolvencyGuard;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * The platform admin's decision on a correction (ADR 0028), always with a
 * written reason the requester sees. Only a platform admin decides.
 *
 * Approving runs in one transaction: it claims the request (only a
 * requested one can be decided, so two admins pressing at once decide it
 * once), locks the item, re-reads every other correction on it and refuses
 * anything that would refund more than was paid. It then writes the
 * correction's actions. A simulated action completes in the same
 * transaction; a Stripe action is sent by CorrectionProcessor after the
 * commit, and its ledger lines are written when Stripe's webhook confirms.
 */
class CorrectionDecisions
{
    public const NOT_SENT_YET = 'The merchant hasn\'t been paid for this through Stripe yet. Send it first (Reconciliation → Retry owed transfers), then refund.';

    public const REVERSED_IN_DASHBOARD = 'All or part of this payment was reversed in the Stripe dashboard. Sort it out by hand in Stripe, then record a note.';

    /** Cleared while payments were blocked (ADR 0051). */
    public const NOT_FUNDED_YET = 'The merchant is owed this, but there is no Stripe money to pay it from yet. It is sent once there is; refund it after that.';

    /** A simulated refund the merchant isn't owed enough to cover, with no simulated payout to pull it back from (ADR 0033). */
    public const NOTHING_TO_PULL_BACK = 'The shop isn\'t owed enough to cover this refund and has no simulated payout to take it back from, so it would go below zero. Sort it out by hand.';

    public function __construct(private CreditLedger $ledger, private CorrectionProcessor $processor, private SolvencyGuard $solvency) {}

    public function reject(Correction $correction, User $by, string $reason): Correction
    {
        $reason = $this->checkDecider($by, $reason);

        return DB::transaction(function () use ($correction, $by, $reason) {
            $changed = Correction::whereKey($correction->id)->where('status', Correction::STATUS_REQUESTED)->update([
                'status' => Correction::STATUS_REJECTED, 'open_key' => null,
                'decided_by_user_id' => $by->id, 'decided_at' => now(), 'decision_reason' => $reason,
            ]);

            if ($changed === 0) {
                throw new InvalidArgumentException('This request was already decided.');
            }

            return $this->audited(AuditAction::CorrectionRejected, $correction->refresh(), $by);
        });
    }

    /**
     * Refund all or part of a cleared redemption to the employee: chosen menu
     * items (with their snapshotted tax), or for a typed-in amount any amount
     * up to what is left. A Stripe-paid redemption is refunded by reversing
     * that part of its transfer; one with no Stripe transfer (simulated) is
     * refunded at once, netted from what the merchant is owed.
     *
     * With a Local Goods merchant fee (ADR 0029) the employee still gets the
     * whole refund; the merchant gives back the refund less the fee's share
     * (that is what Stripe reverses) and the platform gives back the share.
     *
     * @param  array<int, int>  $quantities  redemption item id => how many (itemized redemptions)
     */
    public function approveRedemptionRefund(Correction $correction, User $by, string $reason, array $quantities = [], ?int $amountCents = null): Correction
    {
        $reason = $this->checkDecider($by, $reason);
        $this->checkType($correction, Correction::TYPE_REDEMPTION_REFUND);

        $correction = $this->solvency->transaction('this refund', function () use ($correction, $by, $reason, $quantities, $amountCents) {
            // Lock the employee (lock order: StripeFunding), the redemption (a second approval
            // on it waits here, then sees this one), its payout and, for a simulated refund,
            // the merchant, before anything is read with a plain SELECT. On MySQL a transaction's snapshot starts at its first plain
            // SELECT (claim() refreshes the correction), so claiming first could leave what
            // the merchant is owed read from before a refund that committed while we waited.
            Employee::whereKey($correction->employee_id)->lockForUpdate()->first();
            $redemption = Redemption::whereKey($correction->redemption_id)->lockForUpdate()->firstOrFail();
            $payout = MerchantPayout::where('redemption_id', $redemption->id)->lockForUpdate()->first();

            if ($payout === null) {
                Merchant::whereKey($redemption->merchant_id)->lockForUpdate()->first();
            }

            $this->claim($correction, $by, $reason);

            if (! $redemption->isApproved()) {
                throw new InvalidArgumentException('Only a cleared redemption can be refunded.');
            }

            if ($payout?->wasReversedInStripe()) {
                throw new InvalidArgumentException(self::REVERSED_IN_DASHBOARD);
            }

            if ($payout !== null && $payout->status !== MerchantPayout::STATUS_SENT) {
                throw new InvalidArgumentException($payout->status === MerchantPayout::STATUS_UNFUNDED ? self::NOT_FUNDED_YET : self::NOT_SENT_YET);
            }

            if ($redemption->items()->exists()) {
                $refund = CorrectionLimits::itemRefund($redemption, $quantities, $correction->id);
            } else {
                $refund = ['amount_cents' => CorrectionLimits::amountRefund($redemption, (int) $amountCents, $correction->id),
                    'subtotal_cents' => null, 'tax_cents' => null, 'tax_lines' => null, 'items' => []];
            }

            // The overall guard, whatever the kind of refund.
            if (CorrectionLimits::redemptionRefundedCents($redemption, $correction->id) + $refund['amount_cents'] > $redemption->amount_cents) {
                throw new InvalidArgumentException('That would refund more than this redemption was for.');
            }

            // The Local Goods merchant fee's share (ADR 0029), fixed now like the tax. 0 with no fee.
            $fee = CorrectionLimits::feeShare($redemption, $refund['amount_cents'], $correction->id);
            $correction->update(array_intersect_key($refund, array_flip(['amount_cents', 'subtotal_cents', 'tax_cents', 'tax_lines'])) + ['fee_cents' => $fee]);
            foreach ($refund['items'] as $item) {
                $correction->items()->create($item);
            }

            if ($payout !== null && $refund['amount_cents'] === $fee) {
                // All of it is fee the merchant never received: nothing to reverse in Stripe.
                $this->ledger->refundRedemption($correction, $refund['amount_cents']);
                $correction->actions()->create(['kind' => CorrectionAction::KIND_FEE_ONLY, 'merchant_payout_id' => $payout->id, 'amount_cents' => 0,
                    'status' => CorrectionAction::STATUS_SUCCEEDED, 'completed_at' => now()]);
                $this->complete($correction);
            } elseif ($payout === null) {
                // Simulated: deducted from what the merchant is still owed through simulated
                // payouts; any part it was already paid is pulled back (simulated), so it never
                // goes below zero (ADR 0033). Never from what waits for a Stripe transfer.
                [$from, $pullBack] = $this->simulatedPullBack($redemption, $refund['amount_cents'] - $fee);
                $this->ledger->refundRedemption($correction, $refund['amount_cents'], $from, pulledBackCents: $pullBack);
                $correction->actions()->create(['kind' => CorrectionAction::KIND_SIMULATED, 'amount_cents' => $refund['amount_cents'],
                    'merchant_payout_id' => $from?->id, 'status' => CorrectionAction::STATUS_SUCCEEDED, 'completed_at' => now()]);
                $this->complete($correction);
            } else {
                // Stripe reverses what the merchant received for this part: the refund less the fee share.
                $correction->actions()->create(['kind' => CorrectionAction::KIND_TRANSFER_REVERSAL, 'merchant_payout_id' => $payout->id,
                    'amount_cents' => $refund['amount_cents'] - $fee, 'status' => CorrectionAction::STATUS_PENDING]);
                $correction->update(['status' => Correction::STATUS_PROCESSING]);
            }

            return $this->audited(AuditAction::CorrectionApproved, $correction, $by);
        });

        // After the commit: a Stripe problem never undoes the decision; it is written on the correction.
        $this->processor->run($correction->refresh());

        return $correction->refresh();
    }

    /**
     * Refund unspent credits to the employer, up to its balance (credits
     * bought and not given out). The credits are held at once. The refund
     * goes back to the payments that bought them, newest first: merchant
     * transfers are funded oldest first, so the newest payments are the
     * least likely to have been claimed. Each payment gives back at most
     * what is left of it (credits only, never the platform fee; for a Stripe
     * payment, less what transfers claimed). A Stripe payment gets a Stripe
     * refund; a simulated purchase is returned at once, simulated.
     */
    public function approveEmployerRefund(Correction $correction, User $by, string $reason, int $amountCents): Correction
    {
        $reason = $this->checkDecider($by, $reason);
        $this->checkType($correction, Correction::TYPE_EMPLOYER_REFUND);

        $correction = $this->solvency->transaction('this refund of unspent credits', function () use ($correction, $by, $reason, $amountCents) {
            // Lock the employer (as allocating credits does), then its purchases,
            // before anything is read with a plain SELECT. On MySQL a transaction's
            // snapshot starts at its first plain SELECT (claim() refreshes the
            // correction), so claiming first could leave the balance below read
            // from before an allocation that committed while we waited for the lock.
            $employer = Employer::whereKey($correction->employer_id)->lockForUpdate()->firstOrFail();
            $purchases = CreditPurchase::where('employer_id', $employer->id)->whereIn('status', CreditPurchase::PAID_STATUSES)
                ->orderByDesc('purchased_at')->orderByDesc('id')->lockForUpdate()->get();

            OpenShortfalls::refuseRefund($employer->id);
            $this->claim($correction, $by, $reason);

            if ($amountCents <= 0) {
                throw new InvalidArgumentException('Enter an amount more than $0.00.');
            }

            // No more than the employer can see: a refund of more would show credit that just came back (ReturnedCredit).
            if ($amountCents > ($ready = $employer->readyCents())) {
                throw new InvalidArgumentException('Only '.Money::format(max(0, $ready)).' of unspent credits can be refunded.');
            }

            ['plan' => $plan, 'short_cents' => $short] = CorrectionLimits::employerPlan($purchases, $amountCents);

            if ($short > 0) {
                throw new InvalidArgumentException('Only '.Money::format($amountCents - $short).' can go back to the payments that bought these credits.'
                    .($purchases->contains(fn (CreditPurchase $p) => $p->hasDisputeHoldingMoney()) ? ' Stripe refuses refunds of a payment with an open or lost dispute.' : ''));
            }

            $correction->update(['amount_cents' => $amountCents]);
            $this->ledger->holdEmployerRefund($correction, $amountCents);

            foreach ($plan as [$purchase, $take]) {
                // In a sandbox (ADR 0045 addendum) a card purchase was paid on the separate sandbox Stripe
                // account; its refund is simulated, recorded in the sandbox only, and nothing is sent to Stripe.
                $simulated = ! $purchase->isStripe() || Sandbox::active();
                $correction->actions()->create([
                    'kind' => $simulated ? CorrectionAction::KIND_SIMULATED : CorrectionAction::KIND_CARD_REFUND,
                    'credit_purchase_id' => $purchase->id, 'amount_cents' => $take,
                    'status' => $simulated ? CorrectionAction::STATUS_SUCCEEDED : CorrectionAction::STATUS_PENDING,
                    'completed_at' => $simulated ? now() : null,
                ]);
                if ($simulated) {
                    $this->ledger->completeEmployerRefund($correction, $purchase, $take);
                }
            }

            if (! self::completeIfDone($correction)) {
                $correction->update(['status' => Correction::STATUS_PROCESSING]);
            }

            return $this->audited(AuditAction::CorrectionApproved, $correction, $by);
        });

        $this->processor->run($correction->refresh());

        return $correction->refresh();
    }

    /**
     * "I wasn't paid": the merchant is owed a Stripe transfer the ledger
     * shows but never got. Reuses the existing payout path (the same as
     * Reconciliation → Retry owed transfers): the payout row itself is sent,
     * for exactly its amount, through MerchantPayouts and the TransferGate.
     * No new kind of Stripe transfer. A sent or simulated payout has nothing
     * owed; one reversed in the Stripe dashboard is sorted out by hand.
     */
    public function approveMerchantAdjustment(Correction $correction, User $by, string $reason): Correction
    {
        $reason = $this->checkDecider($by, $reason);
        $this->checkType($correction, Correction::TYPE_MERCHANT_ADJUSTMENT);

        $correction = DB::transaction(function () use ($correction, $by, $reason) {
            $this->claim($correction, $by, $reason);
            $payout = MerchantPayout::whereKey($correction->merchant_payout_id)->lockForUpdate()->firstOrFail();

            if ($payout->wasReversedInStripe()) {
                throw new InvalidArgumentException(self::REVERSED_IN_DASHBOARD);
            }

            if ($payout->status === MerchantPayout::STATUS_UNFUNDED) {
                throw new InvalidArgumentException(self::NOT_FUNDED_YET);
            }

            if (! in_array($payout->status, MerchantPayout::SENDABLE_STATUSES, true)) {
                throw new InvalidArgumentException($payout->status === MerchantPayout::STATUS_SENT
                    ? 'This payout was transferred ('.$payout->stripe_transfer_id.'), so nothing is owed on it. Reject the request with what you found.'
                    : 'Simulated payouts move no real money, so there is nothing to send.');
            }

            if ($payout->amount_cents > $payout->merchant->payableCents()) {
                throw new InvalidArgumentException('The ledger shows less than '.Money::format($payout->amount_cents).' owed to this merchant, so nothing is sent.');
            }

            $correction->update(['amount_cents' => $payout->amount_cents, 'status' => Correction::STATUS_PROCESSING]);
            $correction->actions()->create(['kind' => CorrectionAction::KIND_ADJUSTMENT_TRANSFER, 'merchant_payout_id' => $payout->id,
                'amount_cents' => $payout->amount_cents, 'status' => CorrectionAction::STATUS_PENDING]);

            return $this->audited(AuditAction::CorrectionApproved, $correction, $by);
        });

        $this->processor->run($correction->refresh());

        return $correction->refresh();
    }

    /**
     * Stop a failed correction: nothing more is sent, and an employer
     * refund's credits that never went back are the employer's again. Not
     * while any part's outcome at Stripe is still unknown (a lost answer):
     * retry first, so a refund that did happen is never also released. Stripe
     * is asked once more before anything is released (ADR 0048).
     */
    public function close(Correction $correction, User $by, string $reason): Correction
    {
        $reason = $this->checkDecider($by, $reason);
        $this->processor->refuseCloseIfStripeActed($correction);

        return $this->solvency->transaction('closing this correction', function () use ($correction, $by, $reason) {
            $changed = Correction::whereKey($correction->id)->where('status', Correction::STATUS_FAILED)
                ->whereDoesntHave('actions', fn ($q) => $q->where('status', CorrectionAction::STATUS_PROCESSING))
                ->update(['status' => Correction::STATUS_CLOSED, 'open_key' => null, 'decision_reason' => $reason, 'decided_by_user_id' => $by->id]);

            if ($changed === 0) {
                throw new InvalidArgumentException('Only a failed correction with no step still waiting on Stripe can be closed. Retry it first.');
            }

            $correction->refresh();
            $unsent = (int) $correction->actions()->where('status', '!=', CorrectionAction::STATUS_SUCCEEDED)->sum('amount_cents');

            if ($correction->type === Correction::TYPE_EMPLOYER_REFUND && $unsent > 0) {
                $this->ledger->releaseEmployerRefund($correction, $unsent);
            }

            return $this->audited(AuditAction::CorrectionClosed, $correction, $by);
        });
    }

    /**
     * Retry a failed (or unconfirmed) correction's Stripe actions. Safe to
     * press any number of times: Stripe is asked what it has first, an action
     * whose outcome is unknown keeps its idempotency key, and only a clear
     * refusal with nothing at Stripe gets a new one (ADR 0048).
     */
    public function retry(Correction $correction, User $by): Correction
    {
        $this->checkDecider($by, 'retry');

        if (! in_array($correction->status, [Correction::STATUS_FAILED, Correction::STATUS_PROCESSING], true)) {
            throw new InvalidArgumentException('Only a failed or processing correction can be retried.');
        }
        // Sending a refused refund again is new money leaving (ADR 0051). One that is still processing may already be at Stripe, so it can be finished.
        if ($correction->type === Correction::TYPE_EMPLOYER_REFUND && $correction->status === Correction::STATUS_FAILED) {
            OpenShortfalls::refuseRefund($correction->employer_id);
        }

        // On record before Stripe is asked for anything.
        DB::transaction(fn () => $this->audited(AuditAction::CorrectionRetried, $correction, $by));
        $this->processor->run($correction);

        return $correction->refresh();
    }

    /** The audit log's line, saved with the decision or not at all (ADR 0056). */
    private function audited(AuditAction $action, Correction $correction, User $by): Correction
    {
        AuditLog::record($action, $by, $correction, ['kind' => $correction->type, 'amount_cents' => $correction->amount_cents]);

        return $correction;
    }

    /** Marks a correction completed once every action has succeeded. Call inside the transaction that finished the last one. */
    public function complete(Correction $correction): void
    {
        self::completeIfDone($correction);
    }

    public static function completeIfDone(Correction $correction): bool
    {
        if ($correction->actions()->where('status', '!=', CorrectionAction::STATUS_SUCCEEDED)->exists()) {
            return false;
        }

        return Correction::whereKey($correction->id)->whereIn('status', [Correction::STATUS_APPROVED, Correction::STATUS_PROCESSING, Correction::STATUS_FAILED])
            ->update(['status' => Correction::STATUS_COMPLETED, 'open_key' => null, 'completed_at' => now(), 'failure_reason' => null]) > 0;
    }

    /** Only a requested correction can be decided; this flips it to approved, or refuses. Inside the approval transaction. */
    private function claim(Correction $correction, User $by, string $reason): void
    {
        $changed = Correction::whereKey($correction->id)->where('status', Correction::STATUS_REQUESTED)->update([
            'status' => Correction::STATUS_APPROVED,
            'decided_by_user_id' => $by->id, 'decided_at' => now(), 'decision_reason' => $reason,
        ]);

        if ($changed === 0) {
            throw new InvalidArgumentException('This request was already decided.');
        }

        $correction->refresh();
    }

    /**
     * For a simulated refund: the merchant gives back $cents (the refund less
     * its fee share). What it is still owed through simulated payouts covers
     * that first; the rest, if any, was already paid out, so it comes back
     * from its latest simulated payout. Returns [that payout, the part pulled
     * back], or [null, null] when what it is owed covers it all.
     *
     * @return array{0: ?MerchantPayout, 1: ?int}
     */
    private function simulatedPullBack(Redemption $redemption, int $cents): array
    {
        $merchant = Merchant::whereKey($redemption->merchant_id)->lockForUpdate()->firstOrFail();
        $short = $cents - max(0, $merchant->owedSimulatedCents());

        if ($short <= 0) {
            return [null, null];
        }

        $from = MerchantPayout::where('merchant_id', $merchant->id)->where('status', MerchantPayout::STATUS_SIMULATED)
            ->orderByDesc('paid_at')->orderByDesc('id')->first()
            ?? throw new InvalidArgumentException(self::NOTHING_TO_PULL_BACK);

        return [$from, $short];
    }

    private function checkDecider(User $by, string $reason): string
    {
        if (! $by->hasRole(Role::PlatformAdmin)) {
            throw new LogicException('Only a platform admin decides corrections.');
        }

        if (($reason = trim($reason)) === '') {
            throw new InvalidArgumentException('Write a reason. The person who asked will see it.');
        }

        return $reason;
    }

    private function checkType(Correction $correction, string $type): void
    {
        if ($correction->type !== $type) {
            throw new LogicException('That is not a '.str_replace('_', ' ', $type).'.');
        }
    }
}
