<?php

namespace App\Http\Controllers\Merchant;

use App\Models\Merchant;
use App\Support\CurrentOrganization;
use Illuminate\Http\Request;

trait ResolvesMerchant
{
    /** The merchant's own business; a judge sees the demo merchant (is_demo only), read-only. */
    private function merchant(Request $request): Merchant
    {
        $merchant = $request->user()->isReadOnly()
            ? CurrentOrganization::demoMerchant()
            : $request->user()->merchant;

        abort_if($merchant === null, 403, 'No business is linked to this login yet.');

        return $merchant;
    }
}
