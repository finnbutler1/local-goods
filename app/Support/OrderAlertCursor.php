<?php

namespace App\Support;

use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\Sandbox\Sandbox;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The merchant sale pop-up's cursor (SaleAlert): the highest redemption id
 * the open page has seen (never a count), plus which database that id came
 * from.
 *
 * Ids only line up within one database. A tab opened on the live site keeps
 * polling after a sandbox starts in another tab (the sandbox cookie covers
 * the whole site), and Start over copies a fresh template whose ids begin
 * again lower; in both, "newer than 475" found nothing (2026-12-08). So each
 * cursor carries a scope, and a cursor from another scope falls back to the
 * time of the tab's last answer instead of its id.
 *
 * The rows are the merchant's "Redemptions received" list
 * (MerchantSales::received): both kinds of sale, every status, so each new
 * row there is one pop-up. Each status is worded plainly (message()).
 */
final class OrderAlertCursor
{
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
    public static function sales(Merchant $merchant): HasMany
    {
        return MerchantSales::received($merchant);
    }

    public static function latestFor(Merchant $merchant): int
    {
        return (int) self::sales($merchant)->max('id');
    }

    /**
     * What the pop-up says about one sale, as its row in the list stands now.
     * Only what the merchant dashboard already shows: initials, the items,
     * the amount and the kind of sale. "just bought" only once it cleared; a
     * held sale says "Waiting for a person" and never "paid"; a cancelled one
     * or one not approved says so with the list's own "not owed". No fraud words.
     * Load `decision` (cancelled or denied), `employee` and `items`.
     */
    public static function message(Redemption $sale): string
    {
        $who = $sale->employee->initials();
        $summary = $sale->itemsSummary();
        $what = ($summary === null ? '' : "{$summary} · ").Money::format($sale->amount_cents);
        $kind = $sale->isInPerson() ? 'in person' : 'to go';

        return match (true) {
            $sale->isApproved() && $summary === null => "{$who} just paid {$what} ({$kind})",
            $sale->isApproved() => "{$who} just bought {$what} ({$kind})",
            $sale->isUnderReview() => "Waiting for a person: {$what} from {$who} ({$kind})",
            $sale->isCancelled() => "Cancelled: {$what} from {$who} ({$kind}), not owed",
            default => "Not approved: {$what} from {$who} ({$kind}), not owed",
        };
    }
}
