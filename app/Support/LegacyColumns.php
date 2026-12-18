<?php

namespace App\Support;

use App\Enums\Role;
use Illuminate\Support\Facades\Schema;

/**
 * Retiring users.role, employers.bid_id and merchants.bid_id (ADR 0047
 * step 11). Part A stops every read and every bid_id write. users.role is
 * still written where a login is made, only so the PREVIOUS release keeps
 * working if deploy 1 is rolled back: it knows judges only by role = judge,
 * and uses the role to pick a default membership and the sandbox merchant
 * login. Nothing in this release reads it.
 *
 * Once the column is gone (part B's migration) rollbackRole() writes
 * nothing, so this release also runs after the drop: uploading the part A
 * zip is the first recovery step for part B.
 *
 * Part B deletes this class with every call to it. Its migration refuses
 * while the class exists. Tests\Unit\LegacyColumnsScanTest checks ALLOWLIST
 * is exactly the set of places that still touch the three columns.
 */
final class LegacyColumns
{
    /**
     * file => [hits, why]: every place that still touches a retired column.
     * Hits are counted by LegacyColumnsScanTest (a `LegacyColumns::` call
     * or a touch of a retired column).
     */
    public const ALLOWLIST = [
        'app/Services/ReviewerLinks.php' => [1, 'A new reviewer: the previous release knows judges only by users.role = judge.'],
        'app/Services/Invitations/Invitations.php' => [1, 'A login made by an invite: the previous release picks the default membership by users.role.'],
        'app/Services/Districts/MerchantApplications.php' => [1, 'A shop\'s login at go-live: the previous release picks the default membership by users.role.'],
        'app/Services/Sandbox/SandboxTemplateBuilder.php' => [2, 'Sandbox logins: the previous release finds the sandbox merchant login by users.role, and an app-only rollback keeps the same template file.'],
        'database/seeders/DemoAccountSeeder.php' => [2, 'The demo logins and the public judge: the previous release reads users.role for judges and the default membership.'],
        'tests/Feature/LegacyColumnsGoneTest.php' => [7, 'Drops the three columns to prove this release runs after part B. Part B deletes it: the drop is then real.'],
    ];

    private static ?bool $hasRole = null;

    /** ['role' => value] while users.role exists, else nothing (after part B's drop). */
    public static function rollbackRole(Role $role): array
    {
        self::$hasRole ??= Schema::hasColumn('users', 'role');

        return self::$hasRole ? ['role' => $role->value] : [];
    }

    /** Tests that drop or restore the column call this. */
    public static function forget(): void
    {
        self::$hasRole = null;
    }
}
