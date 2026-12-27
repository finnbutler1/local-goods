<?php

namespace App\Services\Payments;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\MerchantPayout;
use App\Models\PayoutRepayment;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Money;
use App\Support\StripeMode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * "Pay again" (ADR 0051): a platform admin pays a merchant what was reversed
 * in the Stripe Dashboard and is owed again. Never automatic, always with a
 * reason, and always for exactly what the ledger says is still owed on that
 * payout: the amount is never typed in.
 *
 * It can never pay twice:
 * - the reversed payout is locked first, so two admins queue; the second sees
 *   the first's decision;
 * - only what came back and hasn't been paid again can be paid (owedCents);
 * - one open decision per payout and one per form (unique in the database);
 * - the new payout has its own Stripe key, kept until a clear refusal, and
 *   Stripe is asked what it has before any retry (StripeSendKey);
 * - the fraud gate and the solvency check are asked again before it is sent.
 *
 * A payment Stripe refuses stays open and the same one is retried. The sale's
 * purchase isn't claimed again: the money that came back pays for it.
 */
class PayAgain
{
    public const NOT_LIVE = 'This merchant is no longer an approved, live merchant, so nothing was sent. The money is still owed.';

    public const NOT_ONBOARDED = 'Stripe says this merchant\'s account can\'t receive money right now, so nothing was sent. The money is still owed.';

    public function __construct(private MerchantPayouts $payouts, private TransferGate $gate) {}

    /** What was reversed on this payout and hasn't been paid again, or being paid again, yet. */
    public static function owedCents(MerchantPayout $payout): int
    {
        return max(0, $payout->reversedCents() - (int) MerchantPayout::whereIn('id', PayoutRepayment::where('reversed_payout_id', $payout->id)->select('payout_id'))->sum('amount_cents'));
    }

    /**
     * @param  int  $reviewedAgainst  the amount the admin saw; refused if it changed since
     * @param  string  $requestKey  one per form shown, so a double click pays once
     *
     * @throws InvalidArgumentException with a plain sentence when nothing was decided. A Stripe failure afterwards never throws: it is on the payout, still owed.
     */
    public function pay(MerchantPayout $payout, int $reviewedAgainst, string $reason, User $by, string $requestKey): PayoutRepayment
    {
        if (! $by->hasRole(Role::PlatformAdmin)) {
            throw new LogicException('Only a platform admin pays a merchant again.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Write a reason of 5 to 500 characters. It is kept with the decision.');
        }
        if (! StripeMode::active()) {
            throw new InvalidArgumentException('Payments aren\'t available right now, so nothing was sent. The money is still owed.');
        }

        try {
            $repayment = DB::transaction(fn () => $this->decide($payout->id, $reviewedAgainst, $reason, $by, $requestKey));
        } catch (UniqueConstraintViolationException) {
            // The lock makes this impossible for two "pay again"s of one payout; the database is the backstop.
            $repayment = self::sentBefore($requestKey, $payout->id, $reviewedAgainst, $reason, $by)
                ?? throw new InvalidArgumentException('This is already being paid again. Nothing more was sent.');
        }

        // Only the request that decided it sends it: the same form again never reaches Stripe (ADR 0052).
        // If the server stopped in between, it is still owed, and Retry owed transfers sends it.
        if ($repayment->wasRecentlyCreated) {
            $this->payouts->sendRepayment($repayment);
        }

        return $repayment->refresh();
    }

    /** What this very form decided before, or null; refused if anything in it changed. */
    private static function sentBefore(string $requestKey, int $payoutId, int $cents, string $reason, User $by): ?PayoutRepayment
    {
        $done = PayoutRepayment::where('request_key', $requestKey)->with('payout')->first();
        if ($done !== null && ($done->reversed_payout_id !== $payoutId || $done->payout->amount_cents !== $cents || $done->reason !== $reason || $done->decided_by_user_id !== $by->id)) {
            throw new InvalidArgumentException('That form was already sent with other details. Open the page again; nothing more was sent.');
        }

        return $done;
    }

    private function decide(int $payoutId, int $reviewedAgainst, string $reason, User $by, string $requestKey): PayoutRepayment
    {
        // First, before any plain read, so everything below includes what a request we waited for did.
        // A reversal's webhook locks the same row before it books anything.
        $payout = MerchantPayout::whereKey($payoutId)->lockForUpdate()->firstOrFail();

        if (($done = self::sentBefore($requestKey, $payout->id, $reviewedAgainst, $reason, $by)) !== null) {
            return $done;
        }

        $open = PayoutRepayment::where('reversed_payout_id', $payout->id)->whereNull('sent_at')->with('payout')->first();
        if ($open !== null) {
            // Older code, during a rollback, records a transfer without marking the decision.
            if (in_array($open->payout->status, MerchantPayout::UNSENT_STATUSES, true)) {
                throw new InvalidArgumentException(Money::format($open->payout->amount_cents).' of this is already being paid again. Nothing more was sent; Retry owed transfers on Reconciliation tries the same payment.');
            }
            PayoutRepayment::markSent($open->payout);
        }

        $owed = self::owedCents($payout);
        if ($owed < 1) {
            throw new InvalidArgumentException('Nothing is owed again on this payout, so nothing was sent.');
        }
        if ($owed !== $reviewedAgainst) {
            throw new InvalidArgumentException('The amount owed has changed since you reviewed it (now '.Money::format($owed).'). Review it again; nothing was sent.');
        }
        $sale = $payout->sale();
        if ($sale === null || ! $this->gate->allows($sale)) {
            throw new InvalidArgumentException('The fraud gate doesn\'t allow this sale to be paid, so nothing was sent.');
        }
        if (! $payout->merchant->isApprovedAndLive()) {
            throw new InvalidArgumentException(self::NOT_LIVE);
        }
        if (! $payout->merchant->isStripeOnboarded()) {
            throw new InvalidArgumentException(self::NOT_ONBOARDED);
        }

        $again = MerchantPayout::create(['merchant_id' => $payout->merchant_id, 'amount_cents' => $owed, 'fee_cents' => 0, 'status' => MerchantPayout::STATUS_OWED]);
        $again->update(['transfer_group' => 'pay-again-'.$again->id]);

        $repayment = PayoutRepayment::create(['reversed_payout_id' => $payout->id, 'payout_id' => $again->id, 'reason' => $reason, 'decided_by_user_id' => $by->id, 'request_key' => $requestKey]);
        AuditLog::record(AuditAction::PaidAgain, $by, $payout, ['amount_cents' => $owed]);

        return $repayment;
    }
}
