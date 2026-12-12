<?php

namespace App\Console\Commands;

use App\Services\Memberships\MembershipTopUp;
use Illuminate\Console\Command;

/**
 * Gives every login with a role the membership it should have, if it has
 * none of that role yet (MembershipTopUp). A dry run unless --apply. Prints
 * counts per role only, never a name, email or id. The predeploy hook ran it
 * with --apply until invites made memberships (ADR 0047 step 6); now it is
 * for the platform admin by hand only (artisan-as-webapp.sh).
 */
class TopUpMemberships extends Command
{
    public const NOTHING_CHANGED = 'Nothing was changed.';

    protected $signature = 'memberships:top-up
        {--apply : Add the missing memberships (otherwise only count them)}';

    protected $description = 'Add the membership each login should have, if missing (dry run unless --apply)';

    public function handle(MembershipTopUp $topUp): int
    {
        $apply = (bool) $this->option('apply');
        $plan = $apply ? $topUp->apply() : $topUp->plan();

        if ($plan['undecided'] !== []) {
            foreach ($plan['undecided'] as $role => $count) {
                $this->error("Can't decide the membership for {$count} {$role} login".($count === 1 ? '' : 's').'.');
            }
            $this->error(self::NOTHING_CHANGED);

            return self::FAILURE;
        }

        $byRole = [];
        foreach ($plan['add'] as [, $role]) {
            $byRole[$role->value] = ($byRole[$role->value] ?? 0) + 1;
        }

        if ($byRole === []) {
            $this->info('Every login already has its membership. '.self::NOTHING_CHANGED);

            return self::SUCCESS;
        }

        $verb = $apply ? 'Added' : 'Would add';
        foreach ($byRole as $role => $count) {
            $this->info("{$verb} {$count} {$role} membership".($count === 1 ? '' : 's').'.');
        }
        if (! $apply) {
            $this->line('Dry run: nothing was written. Run again with --apply to add them.');
        }

        return self::SUCCESS;
    }
}
