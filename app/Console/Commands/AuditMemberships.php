<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Read-only check after a deploy (ADR 0047 steps 5 and 11): every login that
 * isn't a reviewer must have a membership. users.role is retired, so the
 * membership is the only thing that says what a login is.
 *
 * - With an active membership: fine.
 * - With only removed ones: fine (access ended on purpose; they see
 *   "membership ended"). Counted.
 * - With none at all: the failure (exit 1). Part B's migration (dropping
 *   users.role) refuses with the same query: neverLinked().
 *
 * Counts only, never a name, email or id. For the server:
 * `sudo /var/app/current/scripts/artisan-as-webapp.sh memberships:audit`.
 */
class AuditMemberships extends Command
{
    protected $signature = 'memberships:audit';

    protected $description = 'Count logins by membership and those with none at all (read-only)';

    /** Logins that aren't reviewers and have no membership row at all. */
    public static function neverLinked()
    {
        return User::notReviewers()->whereDoesntHave('memberships');
    }

    public function handle(): int
    {
        $reviewers = User::reviewers()->count();
        $active = User::notReviewers()->whereHas('memberships', fn ($q) => $q->active())->count();
        $removedOnly = User::notReviewers()->whereHas('memberships')->whereDoesntHave('memberships', fn ($q) => $q->active())->count();
        $never = self::neverLinked()->count();

        $this->table(['Logins', 'Count'], [
            ['Reviewers (no membership needed)', $reviewers],
            ['With an active membership', $active],
            ['With only removed memberships (access ended)', $removedOnly],
            ['With no membership at all', $never],
        ]);

        $this->table(['Active memberships by role', 'Count'], collect(Role::cases())
            ->reject(fn (Role $role) => $role === Role::Judge)
            ->map(fn (Role $role) => [$role->value, OrganizationMembership::active()->where('role', $role->value)->count()])
            ->all());
        $this->line('Memberships: '.OrganizationMembership::whereNull('revoked_at')->count().' active, '
            .OrganizationMembership::whereNotNull('revoked_at')->count().' removed.');

        if ($never > 0) {
            $this->error($never === 1 ? '1 login has no membership at all.' : "{$never} logins have no membership at all.");

            return self::FAILURE;
        }
        $this->info('Every login that isn\'t a reviewer has a membership.');

        return self::SUCCESS;
    }
}
