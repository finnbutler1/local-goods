<?php

namespace App\Support;

use App\Models\Merchant;
use App\Models\Redemption;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The rows of a merchant's "Redemptions received" list: every redemption at
 * this merchant, both kinds of sale (to go and pay code), every status. The
 * sale pop-up (SaleAlert) reads the same query, so a new row in the list and
 * a pop-up always go together.
 */
final class MerchantSales
{
    /** @return HasMany<Redemption, Merchant> */
    public static function received(Merchant $merchant): HasMany
    {
        return $merchant->redemptions();
    }
}
