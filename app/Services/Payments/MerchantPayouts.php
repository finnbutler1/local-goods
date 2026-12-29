<?php

namespace App\Services\Payments;

use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\PayoutRepayment;
use App\Services\CreditLedger;
use App\Services\Districts\ShopStatus;
use App\Services\Solvency\SolvencyGuard;
use App\Services\Solvency\SolvencyRefused;
use App\Support\StripeEnvironment;
use App\Support\StripeMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends Stripe transfers for a merchant's Stripe-channel payout rows (made
 * by StripeFunding when a redemption clears). Separate charges and
 * transfers: each Transfer carries the funding purchase's transfer_group
 * and its charge as source_transaction. Only ever looks at Stripe-channel
 * rows, so seeded or simulated money owed can't reach Stripe.
 *
 * Called after the clearing transaction has committed, never inside it: a
 * Stripe outage must not block or undo a redemption or a review. Nothing
 * here throws; failures are written on the row (still owed) and retried
 * later (next clear, onboarding finished, or Retry on reconciliation).
 */
class MerchantPayouts
{
    public function __construct(private StripeGateway $stripe, private CreditLedger $ledger, private TransferGate $gate, private SolvencyGuard $solvency, private StripeFunding $funding) {}

    /**
     * send(), but never throws: for callers that just cleared a redemption.
     * Anything unexpected is logged (no keys, no names) and left owed.
     */
    public function sendSafely(Merchant $merchant): void
    {
        try {
            $this->send($merchant);
        } catch (Throwable $e) {
            Log::error('Stripe transfer step failed; amounts stay owed', ['merchant' => $merchant->id, 'type' => class_basename($e)]);
        }
    }

    /**
     * New Stripe money came in: sales cleared while payments were blocked
     * (ADR 0051) are matched to it, then sent like any other. Never throws;
     * what isn't matched or sent stays owed. Never call it inside a transaction.
     */
    public function sendWaitingFor(int $employerId): void
    {
        try {
            $merchants = $this->funding->fundWaiting($employerId);
        } catch (Throwable $e) {
            Log::error('Waiting sales could not be matched to Stripe money; they stay owed', ['employer' => $employerId, 'type' => class_basename($e)]);

            return;
        }

        foreach (Merchant::whereKey($merchants)->orderBy('id')->get() as $merchant) {
            $this->sendSafely($merchant);
        }
    }

    /** @return array{sent: int, failed: int, waiting: int} */
    public function send(Merchant $merchant): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'waiting' => 0];

        if (! StripeMode::active()) {
            return $result;
        }

        $merchant->refresh();
        $rows = $merchant->payouts()->whereIn('status', MerchantPayout::SENDABLE_STATUSES)->orderBy('id')->get();

        if (! $merchant->isStripeOnboarded()) {
            $result['waiting'] = $rows->count();

            return $result;
        }

        foreach ($rows as $row) {
            $outcome = $this->sendOne($merchant, $row);
            $result[$outcome]++;
        }

        return $result;
    }

    /**
     * One key per redemption (ADR 0016): this server, the redemption, when its
     * payout row was made, and how many times Stripe definitely refused it.
     * An unclear answer is retried with the same key, and Stripe is asked what
     * it has before any retry (StripeSendKey, ADR 0048). The
     * server id and the row's time keep keys apart when local and production
     * share a Stripe sandbox, or after a Reset demo reuses redemption ids.
     * A "Pay again" (ADR 0051) has no redemption of its own: its key is the
     * row's, so the reversed transfer is never taken for it.
     */
    public static function idempotencyKey(MerchantPayout $row): string
    {
        return 'lg-transfer-'.StripeEnvironment::instance().'-'.($row->redemption_id !== null ? 'r'.$row->redemption_id : 'p'.$row->id)
            .'-'.$row->created_at->getTimestamp().'-'.$row->attempts;
    }

    /** One "Pay again", right after it was decided. Never throws: anything unexpected leaves it owed, for Retry owed transfers. */
    public function sendRepayment(PayoutRepayment $repayment): void
    {
        $merchant = $repayment->payout->merchant;
        if (! StripeMode::active() || ! $merchant->isStripeOnboarded()) {
            return;
        }

        try {
            $this->sendOne($merchant, $repayment->payout);
        } catch (Throwable $e) {
            Log::error('Paying a merchant again failed; the amount stays owed', ['merchant' => $merchant->id, 'payout' => $repayment->payout_id, 'type' => class_basename($e)]);
        }
    }

    /** @return 'sent'|'failed'|'waiting' */
    private function sendOne(Merchant $merchant, MerchantPayout $row): string
    {
        $was = $this->claim($row);
        if ($was === null) {
            return 'waiting';
        }

        // Tried before: what does Stripe already have for this sale (ADR 0048)?
        if ($was['key'] !== null) {
            try {
                $made = $this->alreadyAtStripe($row);
            } catch (StripeGatewayException $e) {
                $this->settle($row, ['status' => $was['status'], 'failure_reason' => 'Couldn\'t check with Stripe whether this was already sent, so nothing was sent. '.$e->getMessage()]);

                return 'failed';
            }

            if ($made !== null) {
                $this->record($row, $made['id']);

                return 'sent';
            }

            // Clearly refused, and Stripe has nothing for it: the next attempt's key. An unclear answer keeps its own.
            if ($was['status'] === MerchantPayout::STATUS_FAILED && ($next = self::idempotencyKey($row)) !== $row->idempotency_key) {
                if (! $this->settle($row, ['idempotency_key' => $next])) {
                    return 'waiting';
                }
                $row->refresh();
            }
        }

        $sale = $row->sale();
        // A shop that waits for a person's check, or whose payouts are paused, is sent nothing (ADR 0058), read again now. It stays owed.
        if (($hold = ShopStatus::payoutHold($merchant)) !== null) {
            $this->settle($row, ['status' => $was['status'], 'idempotency_key' => $was['key'], 'failure_reason' => $hold]);

            return 'waiting';
        }

        // "Pay again" is only for a merchant still in the program; it stays owed.
        if ($row->repayment !== null && ! $merchant->isApprovedAndLive()) {
            $this->settle($row, ['status' => $was['status'], 'idempotency_key' => $was['key'], 'failure_reason' => PayAgain::NOT_LIVE]);

            return 'waiting';
        }

        if ($sale === null || ! $this->gate->allows($sale)) {
            $this->settle($row, ['status' => $was['status'] === MerchantPayout::STATUS_PENDING ? MerchantPayout::STATUS_PENDING : MerchantPayout::STATUS_FAILED,
                'failure_reason' => 'The transfer gate no longer allows this redemption.']);

            return 'failed';
        }

        // The last line of defence before real money leaves (ADR 0033). Refused: the row is
        // left as it was, still owed, with the reason; nothing is sent, the next send tries again.
        try {
            $this->solvency->beforeTransfer($merchant, $row->amount_cents);
        } catch (SolvencyRefused $e) {
            $this->settle($row, ['status' => $was['status'], 'idempotency_key' => $was['key'], 'failure_reason' => $e->getMessage()]);

            return 'waiting';
        }

        $key = $row->idempotency_key;

        try {
            $transfer = $this->stripe->createTransfer(array_filter([
                'amount' => $row->amount_cents,
                'currency' => config('services.stripe.currency'),
                'destination' => $merchant->stripe_account_id,
                'transfer_group' => $row->transfer_group,
                'source_transaction' => $row->source_charge_id,
                'description' => 'Local Goods: '.($row->repayment !== null ? 'paid again after a reversal, ' : '').'cleared redemption #'.$sale->id.' (test mode)',
                'metadata' => ['lg_payout_key' => $key, 'lg_redemption_id' => (string) $sale->id]
                    // The Local Goods merchant fee held back from this transfer (ADR 0029), only when there is one.
                    + ($row->fee_cents > 0 ? ['lg_merchant_fee_cents' => (string) $row->fee_cents] : [])
                    + StripeEnvironment::tag(),
            ], fn ($v) => $v !== null), $key);
        } catch (StripeGatewayException $e) {
            // No clear answer stays pending (same key next time). A clear refusal is failed:
            // Stripe made no transfer, so the next attempt may use a new key (attempts + 1).
            $this->settle($row, $e->definite
                ? ['status' => MerchantPayout::STATUS_FAILED, 'attempts' => $row->attempts + 1, 'failure_reason' => $e->getMessage()]
                : ['failure_reason' => $e->getMessage()]);

            return 'failed';
        }

        $this->record($row, $transfer['id']);

        return 'sent';
    }

    /**
     * Claims the row for this request, or null when there is nothing to do:
     * already settled, or another request is sending it now. Returns how the
     * row was: a key means an earlier attempt may have reached Stripe.
     *
     * @return array{status: string, key: ?string}|null
     */
    private function claim(MerchantPayout $row): ?array
    {
        $was = DB::transaction(function () use ($row) {
            $fresh = MerchantPayout::whereKey($row->id)->lockForUpdate()->first();

            if ($fresh === null || ! in_array($fresh->status, MerchantPayout::SENDABLE_STATUSES, true)
                || ($fresh->status === MerchantPayout::STATUS_PENDING && StripeSendKey::stillSending($fresh))) {
                return null;
            }

            $was = ['status' => $fresh->status, 'key' => $fresh->idempotency_key];
            $fresh->forceFill(['status' => MerchantPayout::STATUS_PENDING, 'idempotency_key' => $fresh->idempotency_key ?? self::idempotencyKey($fresh),
                'failure_reason' => null, 'updated_at' => now()])->save();

            return $was;
        });

        $row->refresh();

        return $was;
    }

    /** Writes this request's outcome, only if the row is still the one it claimed: a late answer never undoes a recorded transfer. */
    private function settle(MerchantPayout $row, array $outcome): bool
    {
        return MerchantPayout::whereKey($row->id)->where('status', MerchantPayout::STATUS_PENDING)
            ->where('idempotency_key', $row->idempotency_key)->update($outcome) === 1;
    }

    /** The transfer Stripe already made for this row, under any attempt's key. */
    private function alreadyAtStripe(MerchantPayout $row): ?array
    {
        return collect($this->stripe->findTransfers($row->transfer_group))
            ->filter(fn (array $tr) => StripeSendKey::sameItem($tr['metadata']['lg_payout_key'] ?? null, self::idempotencyKey($row)))
            ->sortBy('created')->first();
    }

    private function record(MerchantPayout $row, string $transferId): void
    {
        if (! $this->ledger->recordStripeTransfer($row->refresh(), $transferId) && $row->stripe_transfer_id !== $transferId) {
            Log::critical('Stripe has a second transfer for one payout; a person must check', ['payout' => $row->id, 'recorded' => $row->stripe_transfer_id, 'also' => $transferId]);
        }
    }
}
