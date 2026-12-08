<?php

namespace App\Services;

use App\Models\CreditOptOutChange;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The only place an employee's choice to receive credits changes (ADR 0046).
 *
 * Each change locks the employee row, the same row CreditLedger::allocate
 * locks (after the employer) before it checks the choice. So a gift and an
 * opt-out at the same moment never cross: either the gift commits first and
 * is a normal gift made before the opt-out, or the opt-out commits first and
 * the gift is refused. Credits already in the wallet are never touched.
 *
 * Pressing the same button twice changes nothing and writes no log row.
 */
class CreditOptOut
{
    /** Returns false when the employee had already opted out (nothing changed). */
    public function stop(Employee $employee, User $by): bool
    {
        return $this->change($employee, $by, true);
    }

    /** Returns false when the employee already receives credits (nothing changed). */
    public function start(Employee $employee, User $by): bool
    {
        return $this->change($employee, $by, false);
    }

    private function change(Employee $employee, User $by, bool $optOut): bool
    {
        $changed = DB::transaction(function () use ($employee, $by, $optOut) {
            $locked = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();

            if ($locked->hasOptedOutOfCredits() === $optOut) {
                return false;
            }

            $locked->forceFill(['credits_opted_out_at' => $optOut ? now() : null])->save();

            CreditOptOutChange::create([
                'employee_id' => $locked->id,
                'opted_out' => $optOut,
                'changed_by_user_id' => $by->id,
            ]);

            return true;
        });

        $employee->refresh();

        return $changed;
    }
}
