<?php

namespace App\Support;

use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Models\StripeChange;
use App\Services\Payments\OpenShortfalls;

/**
 * What happened to a purchase that was refunded outside the app or disputed
 * (ADR 0051), in the employer's words: a short label and one or two plain
 * sentences, no Stripe terms or ids. Display only, worked out from the
 * recorded changes and their movements.
 */
final class PurchaseStory
{
    /** @return list<array{label: string, tone: string, sentence: string}> oldest first; empty for a purchase nothing happened to */
    public static function of(CreditPurchase $purchase): array
    {
        return $purchase->stripeChanges->map(fn (StripeChange $change) => self::one($purchase, $change))->filter()->values()->all();
    }

    private static function one(CreditPurchase $purchase, StripeChange $change): ?array
    {
        $out = -(int) $change->movements->where('amount_cents', '<', 0)->sum('amount_cents');
        $gone = -(int) $change->movements->sum('amount_cents');
        $day = $change->stripe_created_at?->copy()->setTimezone('America/New_York')->format('M j, Y');
        $on = $day === null ? '' : ' on '.$day;
        // Who paid for it, from the ledger: the employer's credits, the fee on the purchase, Local Goods, or nobody yet.
        ['credits' => $credits, 'fees' => $fees, 'covered' => $covered, 'open' => $open] = OpenShortfalls::of($change->id);
        $missing = ($credits > 0 ? ' '.Money::format($credits).' of credits came off your balance.' : '')
            .($fees > 0 ? ' '.Money::format($fees).' of it was the platform fee.' : '')
            .($covered > 0 ? ' Local Goods covered '.Money::format($covered).'.' : '')
            .($open > 0 ? ' '.Money::format($open).' is still missing, because those credits had already been given out.' : ' Nothing is owed for it.');
        $say = fn (string $label, string $tone, string $sentence) => compact('label', 'tone', 'sentence');

        if ($change->state === StripeChange::STATE_FLAGGED && $change->movements->isEmpty()) {
            return StripeChange::isInquiry((string) $change->status)
                ? $say('Bank question', 'neutral', 'The cardholder\'s bank asked about this payment'.$on.'. No money has moved and your credits are unchanged.')
                : $say('Being checked', 'hold', 'Something about a refund or dispute of this payment needs checking. Local Goods is looking at it; your credits are unchanged.');
        }
        if ($out === 0) {
            return null;
        }
        $back = Money::format($out - $gone);

        if ($change->kind === StripeChange::KIND_REFUND) {
            return $gone === 0
                ? $say('Refund didn\'t go through', 'neutral', 'A refund of '.Money::format($out).' to the card failed, so the payment stands and what was taken off for it is back.')
                : $say($gone >= $purchase->totalCents() ? 'Refunded' : 'Partly refunded', $open > 0 ? 'hold' : 'neutral', Money::format($gone).' went back to the card'.$on.'.'.$missing);
        }

        return match (true) {
            $gone === 0 => $say('Dispute settled in your favor', 'ok', 'The cardholder\'s bank questioned this payment and then returned the '.$back.'. The payment stands and what was taken off for it is back.'),
            $change->status === 'lost' => $say('Payment reversed by the bank', $open > 0 ? 'hold' : 'neutral', 'The cardholder\'s bank decided to return '.Money::format($gone).' to the card.'.$missing),
            default => $say('Disputed', 'hold', 'The cardholder\'s bank is questioning this payment and has taken '.Money::format($gone).' back while it decides.'.$missing.' If the bank decides for you, it comes back.'),
        };
    }

    /** Why giving credits is paused for this employer and how much is missing, or null when it isn't. */
    public static function paused(Employer $employer): ?string
    {
        $open = OpenShortfalls::forEmployer($employer->id);

        return $open <= 0 ? null : 'Money from one of your card payments went back to the card, and '.Money::format($open)
            .' of the credits it paid for had already been given out. Until that is settled with Local Goods, no new credits can be given and no refund can be approved.'
            .' Credits your team already has still work, and nothing is taken from anyone\'s wallet.';
    }
}
