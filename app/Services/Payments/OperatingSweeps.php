<?php

namespace App\Services\Payments;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\CreditPurchase;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\OperatingAccount;
use App\Models\OperatingSweep;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Solvency\LedgerTranches;
use App\Services\Solvency\SolvencyCheck;
use App\Services\Solvency\SolvencyGuard;
use App\Support\Money;
use App\Support\StripeEnvironment;
use App\Support\StripeMode;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;

/**
 * The only way money Local Goods has earned leaves the customer funds
 * account (ADR 0034): a sweep to Local Goods Operating, decided by the
 * platform admin with a reason, against the amount they reviewed.
 *
 * Reserve, then send. The sweep row and its operating_sweep ledger line are
 * written inside SolvencyGuard::transaction, so the guard checks the
 * position with the sweep already in it: sweeping more than was earned
 * takes the platform account below zero, which is a shortfall in customer
 * funds, and everything rolls back. A Stripe sweep counts as Stripe money
 * out from that moment, so the Stripe floor is checked there too. Only then,
 * after commit, is Stripe asked. A clear refusal, once Stripe shows no
 * transfer for the sweep, writes an operating_sweep_returned line (the money
 * is unswept again). An unclear answer stays pending and reserved, blocks
 * another sweep, and is looked up at Stripe before any retry (ADR 0048).
 *
 * In Stripe test mode only money earned on Stripe-paid activity is swept,
 * by a real transfer; money earned on simulated activity is never swept
 * with real money. With Stripe off, sweeps are simulated (ledger only).
 * Only ever sends to this environment's Local Goods Operating account,
 * never a merchant: that is MerchantPayouts' job.
 */
class OperatingSweeps
{
    private const LOCK = 'operating-sweep';

    public function __construct(private StripeGateway $stripe, private SolvencyGuard $solvency, private SolvencyCheck $check) {}

    /** Simulated only where payments may be; otherwise stripe (a real transfer). sweep() refuses while payments are blocked. */
    public static function channel(): string
    {
        return StripeMode::simulated() ? OperatingSweep::CHANNEL_SIMULATED : OperatingSweep::CHANNEL_STRIPE;
    }

    /** Runs $work while no sweep can start, for the other things that use up earned fees (ADR 0051). @throws LockTimeoutException */
    public static function exclusively(callable $work): mixed
    {
        return Cache::lock(self::LOCK, 30)->block(10, $work);
    }

    /** Fees earned through Stripe and still in the customer funds account: what a refund or a cover may take. */
    public function stripeEarnedAvailable(): int
    {
        return max(0, min((int) CreditLedgerEntry::where('platform', true)->sum('amount_cents'), $this->stripeEarnedUnswept()));
    }

    /** What may be swept now on this server's channel, in cents: never more than the platform account holds. */
    public function sweepable(): int
    {
        $platform = (int) CreditLedgerEntry::where('platform', true)->sum('amount_cents');
        $stripe = $this->stripeEarnedUnswept();

        return max(0, self::channel() === OperatingSweep::CHANNEL_STRIPE ? min($platform, $stripe) : $platform - max(0, $stripe));
    }

    /**
     * Earned on Stripe-paid activity and not yet swept through Stripe:
     * platform fees (both kinds) on Stripe-paid purchases, merchant fees on sales paid
     * out through Stripe, the BID program fee (always Stripe), less what refunds gave back, less Stripe sweeps (net of any that came back).
     */
    public function stripeEarnedUnswept(): int
    {
        $stripeRedemptions = MerchantPayout::whereNotIn('status', [MerchantPayout::STATUS_SIMULATED, MerchantPayout::STATUS_UNFUNDED])->whereNotNull('redemption_id')->select('redemption_id');

        $earned = (int) CreditLedgerEntry::where('platform', true)->whereIn('type', CreditLedgerEntry::PURCHASE_FEE_TYPES)
            ->whereIn('credit_purchase_id', CreditPurchase::where('status', CreditPurchase::STATUS_PAID)->select('id'))->sum('amount_cents')
            + (int) CreditLedgerEntry::where('platform', true)
                ->whereIn('type', [CreditLedgerEntry::TYPE_PLATFORM_MERCHANT_FEE, CreditLedgerEntry::TYPE_PLATFORM_MERCHANT_FEE_RETURNED])
                ->whereIn('redemption_id', $stripeRedemptions)->sum('amount_cents')
            // The BID program fee (ADR 0044) is only ever written from a verified Stripe payment.
            + (int) CreditLedgerEntry::where('platform', true)->where('type', CreditLedgerEntry::TYPE_BID_PROGRAM_FEE)->sum('amount_cents')
            // Given back for refunds made in the Stripe Dashboard, or used to cover a shortfall (ADR 0051).
            + (int) CreditLedgerEntry::whereIn('type', CreditLedgerEntry::STRIPE_PLATFORM_TYPES)->sum('amount_cents');

        $swept = -(int) CreditLedgerEntry::whereIn('type', LedgerTranches::SWEEP_TYPES)
            ->whereIn('operating_sweep_id', OperatingSweep::where('channel', OperatingSweep::CHANNEL_STRIPE)->select('id'))->sum('amount_cents');

        return $earned - $swept;
    }

    /**
     * Reserves the sweep (ledger line, guarded), then sends it. Throws
     * InvalidArgumentException with a plain sentence when it can't be made;
     * SolvencyRefused if the guard refuses. Never throws for a Stripe failure:
     * that is written on the sweep. $whenReserved runs last inside the transaction,
     * before Stripe is asked (ADR 0052).
     */
    public function sweep(User $by, int $cents, string $reason, int $reviewedAgainst, ?Closure $whenReserved = null): OperatingSweep
    {
        if (! $by->hasRole(Role::PlatformAdmin)) {
            throw new LogicException('Only a platform admin sweeps money to Local Goods Operating.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Write a reason of 5 to 500 characters. It is kept with the sweep.');
        }

        PaymentsBlocked::refuse();
        $channel = self::channel();
        $account = OperatingAccount::current();
        if ($channel === OperatingSweep::CHANNEL_STRIPE && ! $account?->transfers_active) {
            throw new InvalidArgumentException('Local Goods Operating is not set up in Stripe yet. Create it on Reconciliation first; nothing was swept.');
        }

        $sweep = self::exclusively(fn () => $this->solvency->transaction('a sweep of '.Money::format($cents).' to Local Goods Operating',
            function () use ($by, $cents, $reason, $reviewedAgainst, $channel, $whenReserved) {
                if (OperatingSweep::where('open_key', OperatingSweep::OPEN_KEY)->lockForUpdate()->exists()) {
                    throw new InvalidArgumentException('Another sweep is still being sent. Retry or wait for it on Reconciliation; nothing was swept.');
                }
                if ($this->check->sweepMismatches() !== []) {
                    throw new InvalidArgumentException('An earlier sweep and the ledger disagree (see Reconciliation). Nothing can be swept until that is sorted out.');
                }

                $sweepable = $this->sweepable();
                if ($reviewedAgainst !== $sweepable) {
                    throw new InvalidArgumentException('The amount that can be swept has changed since you reviewed it (now '.Money::format($sweepable).'). Review again; nothing was swept.');
                }
                if ($cents < 1 || $cents > $sweepable) {
                    throw new InvalidArgumentException('You can sweep between $0.01 and '.Money::format($sweepable).'. Nothing was swept.');
                }

                $stripe = $channel === OperatingSweep::CHANNEL_STRIPE;
                $sweep = OperatingSweep::create([
                    'amount_cents' => $cents, 'channel' => $channel,
                    'status' => $stripe ? OperatingSweep::STATUS_PENDING : OperatingSweep::STATUS_SIMULATED,
                    'open_key' => $stripe ? OperatingSweep::OPEN_KEY : null,
                    'reason' => $reason, 'reviewed_against_cents' => $reviewedAgainst, 'decided_by_user_id' => $by->id,
                    'swept_at' => $stripe ? null : now(),
                ]);
                CreditLedgerEntry::create([
                    'platform' => true, 'amount_cents' => -$cents, 'type' => CreditLedgerEntry::TYPE_OPERATING_SWEEP,
                    'operating_sweep_id' => $sweep->id, 'decided_by' => $by->id,
                    'description' => 'Swept to Local Goods Operating ('.($stripe ? 'Stripe test mode' : 'simulated, no real money').'): '.$reason,
                ]);
                AuditLog::record(AuditAction::MoneySwept, $by, $sweep, ['amount_cents' => $cents]);
                $whenReserved && $whenReserved($sweep);

                return $sweep;
            }));

        return $sweep->isStripe() ? $this->send($sweep) : $sweep;
    }

    /**
     * Sends a pending Stripe sweep, or settles one whose answer was unclear
     * (ADR 0048): Stripe is asked what it has first, then the same key is
     * used. Left alone while another request is sending it. Never throws for a Stripe failure.
     */
    public function send(OperatingSweep $sweep): OperatingSweep
    {
        $sweep->refresh();
        if ($sweep->status !== OperatingSweep::STATUS_PENDING || ! StripeMode::active()) {
            return $sweep;
        }

        $destination = self::destination();
        $triedBefore = $this->claim($sweep);
        if ($triedBefore === null) {
            return $sweep;
        }
        $key = $sweep->idempotency_key;

        if ($triedBefore) {
            try {
                $made = $this->alreadyAtStripe($sweep);
            } catch (StripeGatewayException $e) {
                return $this->stillUnknown($sweep, 'Couldn\'t check with Stripe whether this was already sent, so nothing was sent. '.$e->getMessage());
            }
            if ($made !== null) {
                $this->recordSent($sweep, $made['id']);

                return $sweep;
            }
        }

        try {
            $transfer = $this->stripe->createTransfer([
                'amount' => $sweep->amount_cents,
                'currency' => config('services.stripe.currency'),
                'destination' => $destination,
                'transfer_group' => self::transferGroup($sweep),
                'description' => 'Local Goods: money Local Goods earned, swept to Local Goods Operating (test mode)',
                'metadata' => ['lg_sweep_key' => $key, 'lg_sweep_id' => (string) $sweep->id] + StripeEnvironment::tag(),
            ], $key);
        } catch (StripeGatewayException $e) {
            // No clear answer: stays reserved and pending, same key next time.
            return $e->definite ? $this->refused($sweep, $e) : $this->stillUnknown($sweep, $e->getMessage());
        }

        $this->recordSent($sweep, $transfer['id']);

        return $sweep;
    }

    /**
     * Stripe's transfer.created webhook for a sweep: settles one whose answer
     * never arrived. Null when the transfer isn't a sweep of ours.
     *
     * @return 'recorded'|'already'|'double'|null
     */
    public function confirm(array $transfer, Carbon $at): ?string
    {
        $key = $transfer['metadata']['lg_sweep_key'] ?? null;
        $sweep = $key === null ? null : OperatingSweep::where(function ($q) use ($transfer, $key) {
            $q->where('stripe_transfer_id', $transfer['id'])->orWhere('idempotency_key', $key);
            StripeSendKey::orWhereItem($q, $key);
        })->orderBy('id')->first();

        return $sweep === null ? null : $this->recordSent($sweep, $transfer['id'], $at);
    }

    /** True or false: was it tried before? Null: nothing to do, or another request is sending it now. */
    private function claim(OperatingSweep $sweep): ?bool
    {
        $tried = DB::transaction(function () use ($sweep) {
            $fresh = OperatingSweep::whereKey($sweep->id)->lockForUpdate()->first();
            $tried = $fresh->idempotency_key !== null;

            if ($fresh->status !== OperatingSweep::STATUS_PENDING || ($tried && StripeSendKey::stillSending($fresh))) {
                return null;
            }
            $fresh->forceFill(['idempotency_key' => $fresh->idempotency_key ?? self::idempotencyKey($fresh), 'failure_reason' => null, 'updated_at' => now()])->save();

            return $tried;
        });
        $sweep->refresh();

        return $tried;
    }

    private function alreadyAtStripe(OperatingSweep $sweep): ?array
    {
        return collect($this->stripe->findTransfers(self::transferGroup($sweep)))
            ->filter(fn (array $tr) => StripeSendKey::sameItem($tr['metadata']['lg_sweep_key'] ?? null, self::idempotencyKey($sweep)))
            ->sortBy('created')->first();
    }

    private function stillUnknown(OperatingSweep $sweep, string $why): OperatingSweep
    {
        OperatingSweep::whereKey($sweep->id)->where('status', OperatingSweep::STATUS_PENDING)->update(['failure_reason' => $why]);

        return $sweep->refresh();
    }

    /**
     * Stripe clearly refused. The money only goes back to unswept (and can be
     * swept again under a new key) once Stripe shows no transfer for this
     * sweep, and only if nothing else settled it meanwhile.
     */
    private function refused(OperatingSweep $sweep, StripeGatewayException $e): OperatingSweep
    {
        try {
            $made = $this->alreadyAtStripe($sweep);
        } catch (StripeGatewayException) {
            return $this->stillUnknown($sweep, $e->getMessage().' Local Goods couldn\'t confirm with Stripe that nothing was sent, so the money stays reserved.');
        }
        if ($made !== null) {
            $this->recordSent($sweep, $made['id']);

            return $sweep;
        }

        $this->solvency->transaction('a sweep Stripe refused coming back', function () use ($sweep, $e) {
            $fresh = OperatingSweep::whereKey($sweep->id)->lockForUpdate()->first();
            if ($fresh->status !== OperatingSweep::STATUS_PENDING) {
                return;
            }
            $fresh->update(['status' => OperatingSweep::STATUS_FAILED, 'open_key' => null, 'attempts' => $fresh->attempts + 1, 'failure_reason' => $e->getMessage()]);
            CreditLedgerEntry::create([
                'platform' => true, 'amount_cents' => $fresh->amount_cents, 'type' => CreditLedgerEntry::TYPE_OPERATING_SWEEP_RETURNED,
                'operating_sweep_id' => $fresh->id, 'description' => 'Sweep refused by Stripe, so nothing left the customer funds account: '.$e->getMessage(),
            ]);
        });

        return $sweep->refresh();
    }

    /**
     * Stripe made this transfer. Settles a pending sweep once. If the ledger
     * already says the money came back, or another transfer is recorded, it
     * is flagged for a person and the ledger is left as it is.
     *
     * @return 'recorded'|'already'|'double'
     */
    private function recordSent(OperatingSweep $sweep, string $transferId, ?Carbon $at = null): string
    {
        $outcome = DB::transaction(function () use ($sweep, $transferId, $at) {
            $fresh = OperatingSweep::whereKey($sweep->id)->lockForUpdate()->first();

            if ($fresh->status === OperatingSweep::STATUS_PENDING) {
                $fresh->update(['status' => OperatingSweep::STATUS_SENT, 'open_key' => null, 'stripe_transfer_id' => $transferId, 'swept_at' => $at ?? now(), 'failure_reason' => null]);

                return 'recorded';
            }
            if ($fresh->status === OperatingSweep::STATUS_SENT && $fresh->stripe_transfer_id === $transferId) {
                return 'already';
            }
            if ($fresh->stripe_transfer_id === null) {
                // Returned in the ledger, yet sent: the solvency check fails on this until a person sorts it out.
                $fresh->update(['stripe_transfer_id' => $transferId]);
            }

            return 'double';
        });
        $sweep->refresh();

        if ($outcome === 'double') {
            Log::critical('Stripe has a sweep transfer the ledger does not count as sent; a person must check', ['sweep' => $sweep->id, 'transfer' => $transferId]);
        }
        if ($outcome !== 'already') {
            $this->solvency->afterRecorded('sweep transfer '.$transferId);
        }

        return $outcome;
    }

    /** A person reversed, in full, a transfer for a sweep the ledger says came back: now it did. The id stays in stripe_events. */
    public function extraTransferReversed(string $transferId): void
    {
        OperatingSweep::where('status', OperatingSweep::STATUS_FAILED)->where('stripe_transfer_id', $transferId)->update(['stripe_transfer_id' => null]);
    }

    private static function transferGroup(OperatingSweep $sweep): string
    {
        return 'lg-sweep-'.$sweep->id;
    }

    /**
     * One key per sweep and attempt: this server, the sweep, when it was
     * made, and how many times Stripe definitely refused it.
     */
    public static function idempotencyKey(OperatingSweep $sweep): string
    {
        return 'lg-sweep-'.StripeEnvironment::instance().'-s'.$sweep->id.'-'.$sweep->created_at->getTimestamp().'-'.$sweep->attempts;
    }

    /**
     * Where a sweep may go: this environment's Local Goods Operating account,
     * and never an account a merchant uses. Refuses (LogicException) rather
     * than send anywhere else.
     */
    public static function destination(): string
    {
        $id = OperatingAccount::current()?->stripe_account_id
            ?? throw new LogicException('There is no Local Goods Operating account to sweep to.');

        if (Merchant::where('stripe_account_id', $id)->exists()) {
            throw new LogicException('Refusing to sweep: the operating account id belongs to a merchant.');
        }

        return $id;
    }
}
