<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\OrganizationMembership;
use Illuminate\Console\Command;

/**
 * How many people have credits they can't reach, because their access to the
 * wallet was removed (Finn, 2026-12-30). One number: never who, where or how
 * much. Read-only, and must stay so.
 */
class CountLockedOutCredits extends Command
{
    protected $signature = 'credits:count-locked-out';

    protected $description = 'Read-only: count people whose access was removed while they still had credits';

    public function handle(): int
    {
        $count = Employee::whereNotNull('user_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('organization_memberships')
                ->whereColumn('organization_memberships.user_id', 'employees.user_id')->whereColumn('organization_memberships.organization_id', 'employees.employer_id')
                ->where('organization_type', OrganizationMembership::TYPE_EMPLOYER)->where('role', Role::Employee->value)->whereNull('revoked_at'))
            ->whereIn('id', CreditLedgerEntry::whereNotNull('employee_id')->groupBy('employee_id')->havingRaw('SUM(amount_cents) > 0')->select('employee_id'))
            ->count();

        $this->line("People whose access was removed and who still have credits: {$count}");

        return self::SUCCESS;
    }
}
