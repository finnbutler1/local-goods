<?php

namespace App\Support;

use App\Models\Redemption;
use Illuminate\Support\Collection;

/**
 * The two short lines on Explore about payments that waited for a person
 * (ADR 0066 addendum): what waits, and what was decided lately. The Wallet has
 * the rest. Every outcome is named, in PaymentStatus's words, so a payment
 * that was not approved is as plain as one that was.
 */
final class PaymentsInShort
{
    /** "1 payment waiting · $4.25". @param  Collection<int, Redemption>  $waiting */
    public static function waiting(Collection $waiting): ?string
    {
        return $waiting->isEmpty() ? null
            : $waiting->count().' '.str('payment')->plural($waiting->count()).' waiting · '.Money::format((int) $waiting->sum('amount_cents'));
    }

    /**
     * "1 payment not approved · $8.50", or "1 approved, 1 not approved · See both".
     *
     * @param  Collection<int, array{heading: string, cents: int}>  $decided  PaymentDecisions::recent()
     */
    public static function decided(Collection $decided): ?string
    {
        $outcomes = $decided->countBy('heading');
        $count = $decided->count();
        if ($outcomes->count() > 1) {
            $line = $outcomes->map(fn (int $many, string $heading) => $many.' '.mb_strtolower($heading))->implode(', ');

            return $outcomes->count() > 2 ? $line : $line.' · '.($count === 2 ? 'See both' : 'See all');
        }

        return match ($count) {
            0 => null,
            1 => '1 payment '.mb_strtolower($decided->first()['heading']).' · '.Money::format($decided->first()['cents']),
            default => "{$count} payments ".mb_strtolower($decided->first()['heading']).' · '.($count === 2 ? 'See both' : 'See all'),
        };
    }
}
