<?php

namespace App\Services\Payments;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Employer;
use App\Models\StripeChange;
use App\Models\StripeShortfallSettlement;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\CreditLedger;
use App\Services\Solvency\SolvencyGuard;
use App\Support\Money;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use LogicException;

/**
 * How an open shortfall ends (ADR 0051): a platform admin, with a reason,
 * either collects it from the employer's unspent credits or covers it from
 * fees Local Goods earned through Stripe and has not swept. All or part. One
 * append-only decision and one ledger line; no money moves in Stripe. There
 * is no way to dismiss a shortfall.
 */
class ShortfallSettlements
{
    public function __construct(private CreditLedger $ledger, private OperatingSweeps $sweeps, private SolvencyGuard $solvency) {}

    /**
     * How much of this shortfall can be collected, or covered, right now.
     * For a page to show; settle() asks again with everything locked.
     */
    public function most(StripeChange $change, string $method): int
    {
        $open = OpenShortfalls::of($change->id)['open'];
        if ($method === StripeShortfallSettlement::COVER) {
            return max(0, min($open, $this->sweeps->stripeEarnedAvailable()));
        }
        $purchase = $change->creditPurchase;

        // Never more from the employer than it paid, even when a refund and a dispute took more than that from Stripe,
        // and never simulated credits, which can't pay back real money (StripeCredits).
        return $purchase === null ? 0 : max(0, min($open, Employer::findOrFail($purchase->employer_id)->balanceCents(), StripeCredits::leftCents($purchase->employer_id), CardPaymentChanges::stillTakeable($purchase)));
    }

    /** Why nothing can be settled this way right now. */
    public function whyNone(StripeChange $change, string $method): string
    {
        $purchase = $change->creditPurchase;

        return match (true) {
            $method === StripeShortfallSettlement::COVER => 'Local Goods has no fees earned through Stripe left to cover it with.',
            $purchase === null => 'This was not a credit purchase, so there is no employer to collect from. It can only be covered.',
            Employer::findOrFail($purchase->employer_id)->balanceCents() <= 0 => 'This employer has no unspent credits to collect from yet.',
            StripeCredits::leftCents($purchase->employer_id) <= 0 => 'This employer\'s unspent credits are simulated: no real money was paid for them, so they can\'t settle this. Cover it, or wait until it buys more through Stripe.',
            default => 'This employer has already given back all it paid for this purchase, so the rest can only be covered.',
        };
    }

    /**
     * @param  int  $reviewedAgainst  the open shortfall the admin saw; refused if it changed since
     * @param  string  $requestKey  one per form shown, so a double click settles once; the same key with anything else changed is refused (ADR 0052)
     */
    public function settle(StripeChange $change, string $method, int $cents, string $reason, User $by, int $reviewedAgainst, string $requestKey): StripeShortfallSettlement
    {
        if (! $by->hasRole(Role::PlatformAdmin)) {
            throw new LogicException('Only a platform admin settles a shortfall.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Write a reason of 5 to 500 characters. It is kept with the decision.');
        }
        if ($method === StripeShortfallSettlement::COLLECT && $change->credit_purchase_id === null) {
            throw new InvalidArgumentException('This was not a credit purchase, so there is no employer to collect from. It can only be covered.');
        }

        // Read before the transaction: inside it, the locks must come before any plain read.
        $employerId = $change->creditPurchase?->employer_id;

        $sent = fn () => self::sentBefore($requestKey, ['stripe_change_id' => $change->id, 'method' => $method, 'amount_cents' => $cents,
            'reviewed_against_cents' => $reviewedAgainst, 'reason' => $reason, 'decided_by_user_id' => $by->id]);

        $settle = fn () => $this->solvency->transaction('settling a shortfall', function () use ($employerId, $change, $method, $cents, $reason, $by, $reviewedAgainst, $requestKey, $sent) {
            // The change is locked too: a BID program fee has no employer to lock.
            if ($employerId !== null) {
                Employer::whereKey($employerId)->lockForUpdate()->firstOrFail();
            }
            StripeChange::whereKey($change->id)->lockForUpdate()->first();

            if (($done = $sent()) !== null) {
                return $done;
            }

            $open = OpenShortfalls::of($change->id)['open'];
            if ($open !== $reviewedAgainst) {
                throw new InvalidArgumentException('The shortfall has changed since you reviewed it (now '.Money::format($open).'). Review it again; nothing was settled.');
            }
            $most = $this->most($change, $method);
            if ($cents < 1 || $cents > $most) {
                throw new InvalidArgumentException($most === 0 && $open > 0
                    ? $this->whyNone($change, $method).' Nothing was settled.'
                    : 'You can settle between $0.01 and '.Money::format($most).' this way. Nothing was settled.');
            }

            $settlement = StripeShortfallSettlement::create(['stripe_change_id' => $change->id, 'method' => $method, 'amount_cents' => $cents,
                'reviewed_against_cents' => $reviewedAgainst, 'reason' => $reason, 'decided_by_user_id' => $by->id, 'request_key' => $requestKey]);
            $this->ledger->recordShortfallSettlement($settlement);
            AuditLog::record(AuditAction::ShortfallSettled, $by, $change, ['method' => $method, 'amount_cents' => $cents]);

            return $settlement;
        });

        try {
            $settlement = $method === StripeShortfallSettlement::COVER ? OperatingSweeps::exclusively($settle) : $settle();
        } catch (UniqueConstraintViolationException) {
            // The same click, twice at once: the other one settled it.
            return $sent() ?? throw new InvalidArgumentException('This is being settled right now. Look again in a minute; nothing more was settled.');
        } catch (LockTimeoutException) {
            throw new InvalidArgumentException('A sweep is running right now. Try again in a minute; nothing was settled.');
        }

        $this->solvency->recordFullCheck('settling a shortfall');

        return $settlement;
    }

    /**
     * What this very form settled before, or null.
     *
     * @param  array<string, int|string>  $asked
     */
    private static function sentBefore(string $requestKey, array $asked): ?StripeShortfallSettlement
    {
        $done = StripeShortfallSettlement::where('request_key', $requestKey)->first();
        if ($done !== null && array_diff_assoc($asked, $done->only(array_keys($asked))) !== []) {
            throw new InvalidArgumentException('This form was already sent with other details. Open the page again; nothing more was settled.');
        }

        return $done;
    }
}
