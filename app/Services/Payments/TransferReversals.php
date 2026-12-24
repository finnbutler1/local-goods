<?php

namespace App\Services\Payments;

use App\Models\CreditLedgerEntry;
use App\Models\MerchantPayout;
use App\Models\OperatingSweep;
use App\Models\StripeChange;
use App\Models\StripeMovement;
use App\Models\User;
use App\Services\Corrections\CorrectionProcessor;
use App\Services\CreditLedger;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Transfers and sweeps reversed in the Stripe Dashboard (ADR 0051).
 *
 * The transfer.reversed event is only a prompt to look. read() asks Stripe
 * for the transfer's reversals before the database transaction; if it can't,
 * it throws, nothing is saved, and Stripe sends the event again. Inside the
 * transaction, lock() comes first, then record() books each reversal once,
 * for exactly its amount, by its Stripe balance transaction: a payout owed
 * again, or a sweep back with the unswept fees. Nothing is ever re-sent.
 *
 * Reversals Local Goods made itself, for refunds, are never booked here:
 * CorrectionProcessor::confirmReversal does that, as before. An event that
 * holds only those never reaches Stripe or this class's record().
 *
 * What can't be booked for sure is saved as flagged, with nothing in the
 * ledger, and fails the full solvency check until a person has looked.
 */
class TransferReversals
{
    public const NOT_USD = 'not_in_usd';

    public const NO_MOVEMENT = 'no_balance_transaction';

    public const MORE_THAN_SENT = 'more_than_the_transfer';

    /** The code before ADR 0051 booked the whole transfer as reversed, and Stripe shows another amount. */
    public const BOOKED_BEFORE = 'booked_whole_before_adr_0051';

    public function __construct(private StripeGateway $stripe, private CreditLedger $ledger) {}

    public function payoutFor(array $transfer): ?MerchantPayout
    {
        return MerchantPayout::stripe()
            ->where(function ($q) use ($transfer) {
                $key = $transfer['metadata']['lg_payout_key'] ?? null;
                $q->where('stripe_transfer_id', $transfer['id'] ?? '')->orWhere('idempotency_key', $key ?? '-');
                // An earlier attempt's key still means this payout (ADR 0048).
                StripeSendKey::orWhereItem($q, $key);
            })
            ->first();
    }

    public function sweepFor(array $transfer): ?OperatingSweep
    {
        $key = $transfer['metadata']['lg_sweep_key'] ?? null;

        return $key === null ? null : OperatingSweep::where(function ($q) use ($transfer, $key) {
            $q->where('stripe_transfer_id', $transfer['id'] ?? '')->orWhere('idempotency_key', $key);
            StripeSendKey::orWhereItem($q, $key);
        })->orderBy('id')->first();
    }

    /**
     * Before the transaction: every reversal Stripe has on this transfer now,
     * or null when there is nothing for record() to do (not our transfer, or
     * the event holds only reversals Local Goods made for refunds).
     *
     * @return array{record: MerchantPayout|OperatingSweep, read_at_ms: int, reversals: list<array<string, mixed>>}|null
     *
     * @throws StripeGatewayException when Stripe can't be read
     */
    public function read(array $transfer): ?array
    {
        $record = $this->sweepFor($transfer) ?? $this->payoutFor($transfer);
        if ($record === null || $this->onlyOurs($transfer)) {
            return null;
        }

        return $this->readFor($record, $transfer['id']);
    }

    /** Before the transaction: every reversal Stripe has now on one of our transfers. @throws StripeGatewayException */
    public function readFor(MerchantPayout|OperatingSweep $record, string $transferId): array
    {
        $at = now()->getTimestampMs();

        return ['record' => $record, 'read_at_ms' => $at, 'reversals' => $this->stripe->findReversals($transferId)];
    }

    /** First in the transaction, before any plain read, so what is read after it includes whatever a request we waited for has booked. */
    public function lock(array $read): void
    {
        $read['record']->newQuery()->whereKey($read['record']->id)->lockForUpdate()->first();
    }

    /**
     * Books every Dashboard reversal in $read that isn't booked yet.
     *
     * @param  ?User  $by  the platform admin, only when a person records it ("Record from Stripe")
     * @return array{outcomes: list<string>, flagged: bool}
     */
    public function record(MerchantPayout|OperatingSweep $record, array $read, Carbon $at, ?User $by = null): array
    {
        $outcomes = [];
        $flagged = false;
        $made = collect($read['reversals'])->reject(fn ($r) => CorrectionProcessor::madeReversal($r))->sortBy('created')->values();

        foreach ($made as $reversal) {
            $change = StripeChange::where('stripe_id', $reversal['id'])->first();
            if ($change?->state === StripeChange::STATE_RECORDED) {
                $outcomes[] = 'reversal already recorded: '.$reversal['id'];

                continue;
            }

            $problem = $this->problem($record, $reversal, (int) $made->sum('amount'));
            if ($problem === null && $this->bookedBefore($record) !== null) {
                $outcomes[] = 'reversal already recorded: '.$reversal['id'];

                continue;
            }

            $change ??= new StripeChange(['kind' => StripeChange::KIND_TRANSFER_REVERSAL, 'stripe_id' => $reversal['id']]);
            $change->fill([
                'stripe_parent_id' => $record->stripe_transfer_id,
                $record instanceof MerchantPayout ? 'merchant_payout_id' : 'operating_sweep_id' => $record->id,
                'amount_cents' => (int) $reversal['amount'], 'currency' => (string) $reversal['currency'], 'status' => 'succeeded', 'reason' => $problem,
                'state' => $problem === null ? StripeChange::STATE_RECORDED : StripeChange::STATE_FLAGGED,
                'stripe_created_at' => self::createdAt($reversal), 'read_at_ms' => $read['read_at_ms'],
            ])->save();

            if ($problem !== null) {
                Log::critical('A reversal made in Stripe is not in the ledger; a person must check', ['reversal' => $reversal['id'], 'transfer' => $record->stripe_transfer_id, 'why' => $problem]);
                $outcomes[] = 'flagged, not recorded: reversal '.$reversal['id'].' ('.$problem.')';
                $flagged = true;

                continue;
            }

            $movement = $change->movements()->create([
                'balance_transaction_id' => self::movementId($reversal), 'type' => StripeMovement::TYPE_TRANSFER_REVERSAL,
                'amount_cents' => (int) $reversal['amount'], 'occurred_at' => self::createdAt($reversal), 'recorded_via' => $by === null ? StripeMovement::VIA_WEBHOOK : StripeMovement::VIA_ADMIN,
                'recorded_by_user_id' => $by?->id,
            ]);
            $amount = Money::format($movement->amount_cents);
            if ($record instanceof MerchantPayout) {
                $this->ledger->recordStripeReversal($record, $movement, $at);
                $outcomes[] = 'transfer reversed: '.$amount.' of '.$record->stripe_transfer_id.' owed again';
            } else {
                $this->ledger->recordSweepReversal($record, $movement, $at);
                $outcomes[] = 'sweep reversed: '.$amount.' of '.$record->stripe_transfer_id.' back with the unswept fees';
            }
        }

        return ['outcomes' => $outcomes, 'flagged' => $flagged];
    }

    /** Why this reversal can't be booked, or null. $made is every Dashboard reversal of the transfer, added up. */
    private function problem(MerchantPayout|OperatingSweep $record, array $reversal, int $made): ?string
    {
        $before = $this->bookedBefore($record);

        return match (true) {
            ($reversal['currency'] ?? null) !== 'usd' => self::NOT_USD,
            self::movementId($reversal) === null => self::NO_MOVEMENT,
            // Never booked on top of a line that already gave back the whole transfer.
            $before !== null => $before === $made ? null : self::BOOKED_BEFORE,
            self::cameBackCents($record) + (int) $reversal['amount'] > $record->amount_cents => self::MORE_THAN_SENT,
            default => null,
        };
    }

    /** What the code before ADR 0051 made owed again on this payout (always the whole transfer), or null if it never did. */
    private function bookedBefore(MerchantPayout|OperatingSweep $record): ?int
    {
        if ($record instanceof OperatingSweep) {
            return null;
        }
        $lines = $record->reversalLines()->get(['amount_cents', 'stripe_movement_id']);

        return $lines->contains(fn ($l) => $l->stripe_movement_id === null) ? (int) $lines->sum('amount_cents') : null;
    }

    /** Everything the ledger says came back of this transfer, for refunds or not. */
    private static function cameBackCents(MerchantPayout|OperatingSweep $record): int
    {
        return (int) ($record instanceof MerchantPayout
            ? CreditLedgerEntry::where('merchant_payout_id', $record->id)->whereIn('type', [CreditLedgerEntry::TYPE_PAYOUT_REVERSED, CreditLedgerEntry::TYPE_REFUND_REVERSAL])->sum('amount_cents')
            : $record->reversalLines()->sum('amount_cents'));
    }

    /** Does the event account for every reversed cent with reversals Local Goods made? Stripe lists only the newest few, so the total must match. */
    private function onlyOurs(array $transfer): bool
    {
        $listed = collect($transfer['reversals']['data'] ?? []);

        return $listed->isNotEmpty()
            && (int) $listed->sum('amount') === (int) ($transfer['amount_reversed'] ?? 0)
            && $listed->every(fn ($r) => CorrectionProcessor::madeReversal($r));
    }

    /** Stripe sends an id, or the whole object when expanded. */
    private static function movementId(array $reversal): ?string
    {
        $id = $reversal['balance_transaction'] ?? null;
        $id = is_array($id) ? ($id['id'] ?? null) : $id;

        return is_string($id) && $id !== '' ? $id : null;
    }

    private static function createdAt(array $reversal): ?Carbon
    {
        return isset($reversal['created']) ? Carbon::createFromTimestamp($reversal['created']) : null;
    }
}
