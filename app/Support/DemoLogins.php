<?php

namespace App\Support;

use App\Models\User;
use App\Services\Sandbox\Sandbox;

/**
 * The four shared demo logins (config/demo.php) that judges may be given:
 * BID admin, employer, employee and merchant. Everyone holding one uses the
 * same account, so nothing one person does may lock the others out. The
 * platform admin (Finn's own login) and the read-only judge are not in here.
 */
class DemoLogins
{
    public const ROLES = ['bid_admin', 'employer_admin', 'employee', 'merchant'];

    public const PASSWORD_LOCKED = 'This demo login is shared with other judges, so its password can\'t be changed.';

    public const CREDITS_SETTING_LOCKED = 'Not available on the shared demo account — try it in Try it yourself.';

    /**
     * Whether this login may stop or start receiving credits (ADR 0046). Not a
     * shared login on the live site, like its password: one judge opting the
     * demo employee out would change it for everyone. Inside a sandbox (the
     * visitor's own copy) it always may.
     */
    public static function mayChangeCreditSetting(?User $user): bool
    {
        return Sandbox::active() || ! self::isSharedLogin($user);
    }

    public static function isSharedLogin(?User $user): bool
    {
        return $user !== null && self::isSharedEmail((string) $user->email);
    }

    public static function isSharedEmail(string $email): bool
    {
        return in_array(strtolower(trim($email)), self::emails(), true);
    }

    /** @return list<string> */
    public static function emails(): array
    {
        return collect(self::ROLES)
            ->map(fn (string $role) => strtolower(trim((string) config("demo.accounts.$role.email"))))
            ->filter()
            ->values()
            ->all();
    }
}
