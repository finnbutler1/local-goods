<?php

namespace App\Services\Payments;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\BidProgramFeePayment;
use App\Models\CreditPurchase;
use App\Models\MerchantPayout;
use App\Models\OperatingSweep;
use App\Models\StripeChange;
use App\Models\StripeMovement;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Corrections\CorrectionProcessor;
use App\Services\Solvency\SolvencyGuard;
use App\Support\StripeMode;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * "Record from Stripe" (ADR 0051): a refund, dispute or reversal that Stripe
 * has and the ledger doesn't, because its webhook never came. A platform
 * admin presses the button and the same code that handles the webhook books
 * it: read Stripe, lock, then book each movement once, by Stripe's own id
 * for it. So it can't be booked twice, by a second press or by the webhook
 * arriving later. Nothing is ever sent to Stripe.
 */
class RecordFromStripe
{
    public function __construct(private CardPaymentChanges $payments, private TransferReversals $reversals, private SolvencyGuard $solvency) {}

    /**
     * What reconciliation found, one entry per payment or transfer: that is
     * what gets booked together.
     *
     * @param  list<array{kind: string, id: string, parent: string, cents: int, what: string}>  $unrecorded
     * @return Collection<string, array{parent: string, what: string, items: list<array>, seen: string, cents: int}>
     */
    public static function groups(array $unrecorded): Collection
    {
        return collect($unrecorded)->groupBy('parent')->map(fn (Collection $items, string $parent) => [
            'parent' => $parent, 'what' => $items[0]['what'], 'items' => $items->values()->all(),
            'seen' => self::seen($items->pluck('cents', 'id')->all()), 'cents' => (int) $items->sum(fn ($i) => abs($i['cents'])),
        ]);
    }

    /**
     * @param  string  $parent  Stripe's id of the payment (pi_…) or transfer (tr_…)
     * @param  string  $seen  what the admin was shown (groups()['seen']); refused if Stripe has something else now
     * @return array{outcomes: list<string>, flagged: bool}
     *
     * @throws InvalidArgumentException with a plain sentence when nothing was recorded
     */
    public function record(string $parent, string $seen, User $by): array
    {
        if (! $by->hasRole(Role::PlatformAdmin)) {
            throw new LogicException('Only a platform admin records from Stripe.');
        }
        if (! StripeMode::active()) {
            throw new InvalidArgumentException('Stripe can\'t be read right now, so nothing was recorded.');
        }

        try {
            return $this->book($parent, $seen, $by);
        } catch (StripeGatewayException $e) {
            throw new InvalidArgumentException('Stripe couldn\'t be read, so nothing was recorded: '.$e->getMessage());
        } catch (UniqueConstraintViolationException) {
            throw new InvalidArgumentException('Stripe\'s own message about this arrived at the same moment and recorded it. Nothing was recorded twice.');
        } catch (LockTimeoutException) {
            throw new InvalidArgumentException('A sweep is running right now. Try again in a minute; nothing was recorded.');
        }
    }

    private function book(string $parent, string $seen, User $by): array
    {
        $payment = CreditPurchase::where('stripe_payment_intent_id', $parent)->first() ?? BidProgramFeePayment::where('stripe_payment_intent_id', $parent)->first();
        if ($payment !== null) {
            return $this->bookPayment($payment, $parent, $seen, $by);
        }
        $transfer = MerchantPayout::where('stripe_transfer_id', $parent)->first() ?? OperatingSweep::where('stripe_transfer_id', $parent)->first()
            ?? throw new InvalidArgumentException('Local Goods has no payment or transfer '.$parent.', so nothing was recorded.');

        $read = $this->reversals->readFor($transfer, $parent);
        $done = DB::transaction(function () use ($read, $transfer, $seen, $by) {
            $this->reversals->lock($read);
            $this->assertAsSeen($seen, self::newReversals($read['reversals']));

            AuditLog::record(AuditAction::RecordedFromStripe, $by, $transfer->refresh());

            return $this->reversals->record($transfer, $read, now(), $by);
        });
        $this->solvency->recordFullCheck('recording a reversal of '.$parent.' from Stripe');

        return $done;
    }

    private function bookPayment(CreditPurchase|BidProgramFeePayment $payment, string $parent, string $seen, User $by): array
    {
        // The disputes the admin was shown. Refunds are listed by payment; Stripe has no such list for disputes.
        $disputes = preg_match_all('/(?:^|,)(d[pu]_\w+)=/', $seen, $found) ? $found[1] : [];
        $read = $this->payments->readPayment($payment, $disputes);
        foreach ($read['changes'] as $change) {
            // The id came from a form: it must be a dispute of this very payment.
            if ($change['kind'] === StripeChange::KIND_DISPUTE && $change['is_about'] !== $parent) {
                throw new InvalidArgumentException('That dispute is about another payment, so nothing was recorded.');
            }
        }

        $write = fn () => DB::transaction(function () use ($payment, $read, $seen, $by) {
            $this->payments->lock($read);
            $this->assertAsSeen($seen, self::newMoves($read['changes']));

            AuditLog::record(AuditAction::RecordedFromStripe, $by, $payment);

            return $this->payments->record($read, StripeMovement::VIA_ADMIN, $by);
        });
        $done = CardPaymentChanges::touchesFees($read) ? OperatingSweeps::exclusively($write) : $write();
        $this->solvency->recordFullCheck('recording a refund or dispute of '.$parent.' from Stripe');

        return ['outcomes' => $done['outcomes'], 'flagged' => collect($done['outcomes'])->contains(fn ($o) => str_starts_with($o, 'flagged'))];
    }

    /** @param  array<string, int>  $now  cents not in the ledger yet, by Stripe id */
    private function assertAsSeen(string $seen, array $now): void
    {
        if ($now === []) {
            throw new InvalidArgumentException('This is already in the ledger. Nothing was recorded twice.');
        }
        if (self::seen($now) !== $seen) {
            throw new InvalidArgumentException('Stripe shows something else than when you opened the page. Review it again; nothing was recorded.');
        }
    }

    /** Positive: Stripe took it. Negative: it came back. */
    private static function newMoves(array $changes): array
    {
        $new = [];
        foreach ($changes as $change) {
            $booked = StripeMovement::whereIn('balance_transaction_id', array_column($change['moves'], 'id'))->pluck('balance_transaction_id')->all();
            $cents = -array_sum(array_column(array_filter($change['moves'], fn ($m) => ! in_array($m['id'], $booked, true)), 'cents'));
            if ($cents !== 0 && $change['problem'] === null && ! StripeChange::where('stripe_id', $change['id'])->where('state', StripeChange::STATE_FLAGGED)->exists()) {
                $new[$change['id']] = $cents;
            }
        }

        return $new;
    }

    private static function newReversals(array $reversals): array
    {
        $made = collect($reversals)->reject(fn ($r) => CorrectionProcessor::madeReversal($r));
        $known = StripeChange::whereIn('stripe_id', $made->pluck('id'))->whereIn('state', [StripeChange::STATE_RECORDED, StripeChange::STATE_FLAGGED])->pluck('stripe_id')->all();

        return $made->reject(fn ($r) => in_array($r['id'], $known, true))->mapWithKeys(fn ($r) => [$r['id'] => (int) $r['amount']])->all();
    }

    /** Every id and amount, in one order, so the form can say exactly what was shown. */
    private static function seen(array $cents): string
    {
        ksort($cents);

        return implode(',', array_map(fn ($id, $c) => $id.'='.$c, array_keys($cents), $cents));
    }
}
