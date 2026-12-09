<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Merchant;
use App\Models\User;
use App\Services\Sandbox\Sandbox;
use App\Services\Sandbox\SandboxMerchant;

/**
 * The merchant sale pop-up: which merchant's sales an open page is told
 * about, and what each merchant page carries so resources/js/sale-alert.js
 * can ask (cursor: OrderAlertCursor).
 *
 * Live: only the signed-in merchant's own business. Nobody else (judges
 * included) is a merchant, so nobody else is answered.
 *
 * Inside a "Try it yourself" sandbox one visitor plays every role in one
 * shared session, so while they are the employee buying, their merchant tab
 * is still theirs. There the answer is for the merchant they are viewing as
 * now (SandboxMerchant::viewed, which Change merchant moves), whatever role
 * the session has at this moment. That merchant lives in their own sandbox
 * file, so no one else's sales can be read this way.
 */
final class SaleAlert
{
    public static function merchantFor(?User $user): ?Merchant
    {
        if ($user === null) {
            return null;
        }

        if (Sandbox::active()) {
            return app(SandboxMerchant::class)->viewed();
        }

        if ($user->role !== Role::Merchant || $user->isReadOnly()) {
            return null;
        }

        return $user->merchant;
    }

    /**
     * What a merchant page carries for the script, or null on any other page.
     * Only a page the signed-in merchant is looking at starts polling.
     *
     * @return array{url: string, merchant: string, after: int, scope: string, since: int, own: ?int}|null
     */
    public static function forPage(?User $user, mixed $own = null): ?array
    {
        if ($user === null || $user->role !== Role::Merchant || $user->isReadOnly()) {
            return null;
        }

        $merchant = self::merchantFor($user);
        if ($merchant === null) {
            return null;
        }

        return [
            'url' => route('merchant.orders.new'),
            'merchant' => $merchant->name,
            'after' => OrderAlertCursor::latestFor($merchant),
            'scope' => OrderAlertCursor::scope(),
            'since' => now()->getTimestamp(),
            'own' => is_numeric($own) && (int) $own > 0 ? (int) $own : null,
        ];
    }
}
