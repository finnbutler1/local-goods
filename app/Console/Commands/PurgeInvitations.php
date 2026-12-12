<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Deletes invitations past their keep period (ADR 0047 step 6; /privacy):
 *
 * - an invite nobody used, config('retention.invitation_days') (30) days
 *   after it expired or was revoked, whichever came first;
 * - a used invite once the membership it made is gone (memberships:purge
 *   deleted it). While the membership exists the invite stays: it says who
 *   invited whom, and keeps any removal the invite reversed.
 *
 * Runs daily from the scheduler, after memberships:purge. Prints counts
 * only, never an email.
 */
class PurgeInvitations extends Command
{
    protected $signature = 'invitations:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete unused invitations 30 days after they expired or were revoked, and used ones whose membership is gone';

    public function handle(): int
    {
        $days = (int) config('retention.invitation_days', 30);
        $cutoff = now()->subDays($days);

        $unused = DB::table('invitations')->whereNull('accepted_at')
            ->where(fn ($q) => $q->where('expires_at', '<', $cutoff)->orWhere('revoked_at', '<', $cutoff));
        $orphaned = DB::table('invitations')->whereNotNull('accepted_at')
            // The membership it made or restored: same login, organization and role (a revive keeps one row).
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('organization_memberships')
                ->whereColumn('organization_memberships.user_id', 'invitations.accepted_by_user_id')
                ->whereColumn('organization_memberships.organization_type', 'invitations.organization_type')
                ->whereColumn('organization_memberships.organization_id', 'invitations.organization_id')
                ->whereColumn('organization_memberships.role', 'invitations.role'));

        $unusedCount = $unused->count();
        $orphanedCount = $orphaned->count();
        if (! $this->option('dry-run')) {
            $unused->delete();
            $orphaned->delete();
        }

        $verb = $this->option('dry-run') ? 'Would delete' : 'Deleted';
        $this->info("{$verb} {$unusedCount} unused invitation".($unusedCount === 1 ? '' : 's')." more than {$days} days past expiry or revocation, and {$orphanedCount} used invitation".($orphanedCount === 1 ? '' : 's').' whose membership is gone.');

        return self::SUCCESS;
    }
}
