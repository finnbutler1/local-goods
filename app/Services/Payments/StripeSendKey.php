<?php

namespace App\Services\Payments;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The rule every sender of Stripe money shares (ADR 0048): MerchantPayouts,
 * OperatingSweeps and CorrectionProcessor.
 *
 * - An idempotency key is one item (a payout row, a sweep, a correction
 *   action) plus an attempt number at the end. The same item means the same
 *   money, whatever the attempt.
 * - Before anything is sent a second time, Stripe is asked what it already
 *   has for the item, under any attempt. Found: record it. Nothing there:
 *   an unclear answer is retried with its original key, and only a clear
 *   refusal may move on to a new one. Can't look: send nothing.
 * - A row another request is still sending is left alone.
 */
final class StripeSendKey
{
    /** Longer than a send can take with the SDK's one retry (2 x StripeSdkGateway::TIMEOUT_SECONDS). */
    public const STILL_SENDING_MINUTES = 5;

    public const STILL_UNKNOWN = 'Stripe has not said clearly whether this went through. Local Goods asks Stripe before trying again, so it is never sent twice.';

    /** The key without its attempt number, or null for anything that isn't one of our keys. */
    public static function itemOf(?string $key): ?string
    {
        return preg_match('/^(lg-(?:transfer|sweep|correction)-[a-z0-9-]+)-\d+$/', (string) $key, $m) ? $m[1] : null;
    }

    public static function sameItem(?string $a, ?string $b): bool
    {
        return self::itemOf($a) !== null && self::itemOf($a) === self::itemOf($b);
    }

    /** Adds "or the same item's key, whatever the attempt" to a query. Keys hold no LIKE wildcards (itemOf checks). */
    public static function orWhereItem(Builder $query, ?string $key): void
    {
        if (($item = self::itemOf($key)) !== null) {
            $query->orWhere('idempotency_key', 'like', $item.'-%');
        }
    }

    /**
     * For a row already claimed for sending: is the request that claimed it
     * still waiting for Stripe? Claiming clears failure_reason and every
     * outcome we hear about sets it, so a claimed row with no reason is in
     * flight, until no request could still be running.
     */
    public static function stillSending(Model $row): bool
    {
        return $row->failure_reason === null && $row->updated_at?->gt(now()->subMinutes(self::STILL_SENDING_MINUTES));
    }
}
