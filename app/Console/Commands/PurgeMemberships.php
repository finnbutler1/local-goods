<?php

namespace App\Console\Commands;

use App\Services\Memberships\MembershipRetention;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Deletes removed memberships once their keep period is over (ADR 0047 §6,
 * MembershipRetention): 12 months after removal, or 7 years if the
 * membership touched money. Active memberships are never touched. Runs
 * daily from the scheduler; prints and logs counts only, never a name,
 * email or reason. The one place besides Reset demo that deletes these rows
 * (query builder: the model refuses deletes).
 */
class PurgeMemberships extends Command
{
    protected $signature = 'memberships:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete removed memberships after 12 months (7 years if they touched money)';

    public function handle(MembershipRetention $retention): int
    {
        $due = $retention->due();
        $short = count($due['short']);
        $money = count($due['money']);
        $months = (int) config('retention.membership_removed_months', 12);
        $years = (int) config('retention.financial_record_years', 7);

        if (! $this->option('dry-run') && $short + $money > 0) {
            DB::table('organization_memberships')->whereIn('id', [...$due['short'], ...$due['money']])
                ->whereNotNull('revoked_at')->delete();
            Log::info('memberships:purge', ['short' => $short, 'money' => $money]);
        }

        $verb = $this->option('dry-run') ? 'Would delete' : 'Deleted';
        $this->info("{$verb} {$short} removed membership".($short === 1 ? '' : 's')." older than {$months} months, "
            ."and {$money} that touched money older than {$years} years.");

        return self::SUCCESS;
    }
}
