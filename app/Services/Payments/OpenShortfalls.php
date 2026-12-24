<?php

namespace App\Services\Payments;

use App\Models\CreditLedgerEntry as E;
use App\Models\Employer;
use App\Models\StripeMovement;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What Stripe took out for refunds made in its Dashboard, or disputes, and the ledger
 * could not take back (ADR 0051): credits already given out, or fees already
 * swept. Worked out from the movements and their ledger lines every time,
 * never stored, so it can't drift from them. Read-only.
 *
 * While an employer has an open shortfall, it can't give out credits or have
 * a refund approved, so no more money leaves before a platform admin settles
 * it. Its employees keep and spend what they have; no other employer is
 * affected.
 */
final class OpenShortfalls
{
    /**
     * One change: what Stripe took and has not returned, and which part the
     * ledger took from the employer, from fees, and from Local Goods to cover.
     *
     * @return array{credits: int, fees: int, covered: int, open: int}
     */
    public static function of(int $changeId): array
    {
        $lines = self::lines()->where('c.id', $changeId)->groupBy('e.type')->selectRaw('e.type, SUM(e.amount_cents) as total')->pluck('total', 'type');
        $taken = fn (string ...$types) => -(int) collect($types)->sum(fn ($t) => (int) ($lines[$t] ?? 0));
        $out = [
            'credits' => $taken(E::TYPE_STRIPE_CREDITS_TAKEN, E::TYPE_STRIPE_CREDITS_RETURNED, E::TYPE_SHORTFALL_COLLECTED),
            'fees' => $taken(E::TYPE_STRIPE_FEES_TAKEN, E::TYPE_STRIPE_FEES_RETURNED),
            'covered' => $taken(E::TYPE_SHORTFALL_COVERED, E::TYPE_SHORTFALL_COVER_REPAID),
        ];
        $moved = -(int) DB::table('stripe_movements')->where('stripe_change_id', $changeId)->whereIn('type', StripeMovement::PAYMENT_TYPES)->sum('amount_cents');

        return $out + ['open' => $moved - array_sum($out)];
    }

    /** @return array<int, int> every open shortfall in cents, by stripe_changes id; none means every cent was taken, collected or covered */
    public static function byChange(?int $employerId = null): array
    {
        $moved = DB::table('stripe_movements as m')->join('stripe_changes as c', 'c.id', '=', 'm.stripe_change_id')->whereIn('m.type', StripeMovement::PAYMENT_TYPES);
        $lines = self::lines()->whereIn('e.type', E::STRIPE_PAYMENT_TYPES);
        if ($employerId !== null) {
            $purchases = DB::table('credit_purchases')->where('employer_id', $employerId)->select('id');
            $moved->whereIn('c.credit_purchase_id', $purchases);
            $lines->whereIn('c.credit_purchase_id', clone $purchases);
        }
        $moved = $moved->groupBy('c.id')->selectRaw('c.id, -SUM(m.amount_cents) as total')->pluck('total', 'id');
        if ($moved->isEmpty()) {
            return [];
        }
        $lines = $lines->groupBy('c.id')->selectRaw('c.id, SUM(e.amount_cents) as total')->pluck('total', 'id');

        return $moved->map(fn ($cents, $id) => (int) $cents + (int) ($lines[$id] ?? 0))->filter()->all();
    }

    public static function forEmployer(int $employerId): int
    {
        return array_sum(self::byChange($employerId));
    }

    /** Call once every lock is taken (employer, then employees), so a refund booked just before is seen. */
    public static function refuseGifts(Employer $employer): void
    {
        if (($open = self::forEmployer($employer->id)) > 0) {
            throw new InvalidArgumentException('Giving out credits is paused. A card payment was refunded or disputed in Stripe, and '.Money::format($open)
                .' of it could not be taken back from your unspent credits. Local Goods has to settle that with you first. Credits your team already has still work.');
        }
    }

    /** Call with the employer locked. */
    public static function refuseRefund(int $employerId): void
    {
        if (($open = self::forEmployer($employerId)) > 0) {
            throw new InvalidArgumentException('This employer has an open shortfall of '.Money::format($open).' from a refund or dispute in Stripe. Settle it first: until then none of its refunds can go out.');
        }
    }

    private static function lines()
    {
        return DB::table('credit_ledger_entries as e')
            ->leftJoin('stripe_movements as m', 'm.id', '=', 'e.stripe_movement_id')
            ->leftJoin('stripe_shortfall_settlements as s', 's.id', '=', 'e.stripe_shortfall_settlement_id')
            ->join('stripe_changes as c', fn ($j) => $j->on('c.id', '=', 'm.stripe_change_id')->orOn('c.id', '=', 's.stripe_change_id'));
    }
}
