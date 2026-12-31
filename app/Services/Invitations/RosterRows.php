<?php

namespace App\Services\Invitations;

use App\Models\Employee;
use App\Models\Employer;
use App\Models\Invitation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The employer's roster (ADR 0047 step 6): an HR admin adds someone (a
 * display name; the staff number is the row's id, #014), and may fix the
 * name or remove the row only while nothing hangs on it: no login, no open
 * invite and no money history. Money code is not touched: a row with any
 * money line can't be renamed or removed here at all.
 */
class RosterRows
{
    /**
     * Every table that points at a roster row and records money or a
     * money-related step (RosterRowsTest checks this covers every
     * employee_id column but invitations, which is checked as "open invite").
     */
    public const HISTORY_TABLES = [
        'corrections', 'credit_allocations', 'credit_ledger_entries', 'credit_opt_out_changes',
        'demo_activity_actions', 'employee_leaving_changes', 'pay_codes', 'redemptions',
    ];

    public const NOT_EDITABLE = 'This person can no longer be changed here.';

    public function add(Employer $employer, string $name): Employee
    {
        return Employee::forceCreate(['employer_id' => $employer->id, 'display_name' => trim($name)]);
    }

    /** May the row be renamed or removed? */
    public function mayEdit(Employee $employee): bool
    {
        return $this->editableIds(collect([$employee->id]), $employee->user_id === null ? [$employee->id] : [])->contains($employee->id);
    }

    /**
     * The ids among $ids that may be edited (one query per table, for a whole roster).
     *
     * @param  iterable<int>  $ids
     * @param  list<int>|null  $withoutLogin  ids with no login (null: look them up)
     * @return Collection<int, int>
     */
    public function editableIds(iterable $ids, ?array $withoutLogin = null): Collection
    {
        $ids = collect($ids)->values();
        if ($ids->isEmpty()) {
            return collect();
        }
        $candidates = collect($withoutLogin ?? Employee::whereIn('id', $ids)->whereNull('user_id')->pluck('id')->all());
        foreach (self::HISTORY_TABLES as $table) {
            $candidates = $candidates->diff(DB::table($table)->whereIn('employee_id', $candidates)->distinct()->pluck('employee_id'));
        }
        $candidates = $candidates->diff(Invitation::whereIn('employee_id', $candidates)->open()->pluck('employee_id'));

        return $candidates->values();
    }

    public function rename(Employer $employer, Employee $employee, string $name): Employee
    {
        return DB::transaction(function () use ($employer, $employee, $name) {
            $row = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            if ($row->employer_id !== $employer->id || ! $this->mayEdit($row)) {
                throw new InvalidArgumentException(self::NOT_EDITABLE);
            }
            $row->forceFill(['display_name' => trim($name)])->save();

            return $row;
        });
    }

    public function remove(Employer $employer, Employee $employee): void
    {
        DB::transaction(function () use ($employer, $employee) {
            $row = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            if ($row->employer_id !== $employer->id || ! $this->mayEdit($row)) {
                throw new InvalidArgumentException(self::NOT_EDITABLE);
            }
            // Past (used, revoked or expired) invites keep their row; employee_id goes null.
            Invitation::where('employee_id', $row->id)->update(['employee_id' => null, 'updated_at' => now()]);
            $row->delete();
        });
    }
}
