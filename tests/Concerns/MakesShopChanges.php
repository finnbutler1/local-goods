<?php

namespace Tests\Concerns;

use App\Enums\Role;
use App\Models\Merchant;
use App\Models\MerchantChangeRequest;
use App\Services\Districts\ShopChanges;

/** A live shop asking for a new name or address (ADR 0058). Use with MakesCorrections, FakesDcAddresses and the demo seed. */
trait MakesShopChanges
{
    /** What the forms send, by kind. */
    protected const NEW_NAME = ['name' => 'Kettle & Crumb', 'legal_name' => 'Kettle and Crumb LLC', 'licence_number' => '400399990001'];

    protected const NEW_ADDRESS = ['address' => '1700 K St NW', 'licence_number' => '400399990001'];

    protected function askForChange(string $kind = MerchantChangeRequest::NAME, array $overrides = []): MerchantChangeRequest
    {
        $this->fakeDcAddresses();
        $user = $this->signIn(Role::Merchant);

        return app(ShopChanges::class)->request(Merchant::where('user_id', $user->id)->sole(), $user, $kind,
            $overrides + ($kind === MerchantChangeRequest::NAME ? self::NEW_NAME : self::NEW_ADDRESS));
    }

    /** Every open line explained, on the request as it is now. */
    protected function approveChange(MerchantChangeRequest $change, Role $role = Role::PlatformAdmin): Merchant
    {
        $change = $change->fresh();
        app(ShopChanges::class)->approve($change, $this->signIn($role), 'Example: seen on the new sign.', ShopChanges::key($change),
            array_map(fn () => 'Example: looked at by hand.', $change->checks()));

        return $change->merchant->fresh();
    }
}
