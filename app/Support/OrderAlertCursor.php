<?php

namespace App\Support;

use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\Sandbox\Sandbox;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The merchant new-order alert's cursor: the highest redemption id the open
 * dashboard has seen (never a count), plus which database that id came from.
 *
 * Ids only line up within one database. A tab opened on the live site keeps
 * polling after a sandbox starts in another tab (the sandbox cookie covers
 * the whole site), and Start over copies a fresh template whose ids begin
 * again lower; in both, "newer than 475" found nothing (2026-12-08). So each
 * cursor carries a scope, and a cursor from another scope falls back to the
 * time of the tab's last answer instead of its id.
 *
 * Both kinds of sale are redemptions: to-go orders and pay-code payments
 * (channel in_person). Approved and held ones count; a rejected or cancelled
 * one is not a sale the merchant fills.
 */
final class OrderAlertCursor
{
    public const STATUSES = [Redemption::STATUS_APPROVED, Redemption::STATUS_UNDER_REVIEW];

    /** How far back a cursor from another database may look, by time. */
    public const LOOKBACK_MINUTES = 60;

    public const SCOPE_PATTERN = '/^(live|sb-[0-9a-f]{16})$/';

    /**
     * "live", or for a sandbox a keyed hash of its id (never the token or the
     * id itself). Start over makes a new sandbox id, so a new scope.
     */
    public static function scope(): string
    {
        if (! Sandbox::active()) {
            return 'live';
        }

        return 'sb-'.substr(hash_hmac('sha256', (string) app(Sandbox::class)->id(), (string) config('app.key')), 0, 16);
    }

    /** @return HasMany<Redemption, Merchant> */
    public static function sales(Merchant $merchant)
    {
        return $merchant->redemptions()->whereIn('status', self::STATUSES);
    }

    public static function latestFor(Merchant $merchant): int
    {
        return (int) self::sales($merchant)->max('id');
    }

    /**
     * What the banner says about one sale. Only what the merchant dashboard
     * already shows: initials, amount and the items. A held sale says
     * "Waiting for review", never "paid"; no fraud words.
     */
    public static function message(Redemption $sale): string
    {
        $amount = Money::format($sale->amount_cents);
        $who = $sale->employee->initials();
        $held = $sale->status === Redemption::STATUS_UNDER_REVIEW;

        if ($sale->channel === Redemption::CHANNEL_IN_PERSON) {
            return $held
                ? "Waiting for review: payment of {$amount} from {$who}"
                : "Payment received: {$amount} from {$who}";
        }

        $summary = $sale->itemsSummary();
        $order = $summary === null ? "to-go order from {$who} · {$amount}" : "to-go order from {$who}: {$summary} · {$amount}";

        return $held ? "Waiting for review: {$order}" : 'New '.$order;
    }
}
