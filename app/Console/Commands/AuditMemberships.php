<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Read-only check after a deploy (ADR 0047 step 5): how many logins each
 * role has, and how many of them lack an active membership for that role
 * (they would see "You're not linked to an organization yet"). Counts only,
 * never a name, email or id. Exit 1 when anyone lacks one. For the server:
 * `sudo /var/app/current/scripts/artisan-as-webapp.sh memberships:audit`.
 */
class AuditMemberships extends Command
{
    protected $signature = 'memberships:audit';

    protected $description = 'Count logins by role and those without an active membership (read-only)';

    public function handle(): int
    {
        $missing = 0;
        $rows = [];
        foreach (Role::cases() as $role) {
            $users = User::where('role', $role->value)->count();
            if ($role === Role::Judge) {
                $rows[] = [$role->value, $users, 'no membership needed'];

                continue;
            }
            $without = User::where('role', $role->value)
                ->whereDoesntHave('memberships', fn ($q) => $q->where('role', $role->value)->whereNull('revoked_at'))
                ->count();
            $missing += $without;
            $rows[] = [$role->value, $users, (string) $without];
        }

        $this->table(['Role', 'Logins', 'Without an active membership'], $rows);
        $this->line('Memberships: '.OrganizationMembership::whereNull('revoked_at')->count().' active, '
            .OrganizationMembership::whereNotNull('revoked_at')->count().' removed.');

        if ($missing > 0) {
            $this->error($missing === 1 ? '1 login has no active membership for its role.' : "{$missing} logins have no active membership for their role.");

            return self::FAILURE;
        }
        $this->info('Every login has an active membership for its role.');

        return self::SUCCESS;
    }
}
