<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Models\Employee;
use App\Models\EmployeeGroup;
use App\Models\Employer;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Groups with their own monthly amount (ADR 0061): the only writer of
 * employee_groups and employees.employee_group_id. One group per person, or
 * none: the employer's standard amount. Giving nobody anything by itself.
 *
 * A group must never be a way around the five-person rule: nothing that shows
 * spending, participation or what is left reads one. Archived, never deleted.
 * Locks the employer, then the people.
 */
class EmployeeGroups
{
    /** Archived ones included: a list an HR admin can still read. */
    public const MOST = 50;

    public const TAKEN = 'You already have a group with that name. It may be archived: look below.';

    public const TOO_MANY = 'You have 50 groups, which is the most. Bring back an archived one and change it.';

    public const NOT_EMPTY = 'Move everyone out of this group first. Then you can archive it.';

    public const ARCHIVED = 'That group is archived. Bring it back first.';

    public const NOT_YOURS = 'Someone you chose isn\'t on your roster any more, or has left. Nobody was moved.';

    /** @param  ?Closure(EmployeeGroup): void  $whenMade  runs inside the transaction (FormAttempt::finish) */
    public function add(Employer $employer, string $name, int $cents, User $by, ?Closure $whenMade = null): EmployeeGroup
    {
        return $this->locked($employer, function () use ($employer, $name, $cents, $by, $whenMade) {
            if (EmployeeGroup::where('employer_id', $employer->id)->count() >= self::MOST) {
                throw new InvalidArgumentException(self::TOO_MANY);
            }
            $this->nameIsFree($employer, $name);
            $group = EmployeeGroup::create(['employer_id' => $employer->id, 'name' => trim($name), 'monthly_cents' => $cents]);
            $this->record($by, $group, ['change' => 'added', 'monthly_cents' => $cents]);
            $whenMade && $whenMade($group);

            return $group;
        });
    }

    public function change(EmployeeGroup $group, string $name, int $cents, User $by): void
    {
        $this->locked($group->employer, function () use ($group, $name, $cents, $by) {
            $row = $this->fresh($group);
            $before = $row->monthly_cents;
            if ($row->name === trim($name) && $before === $cents) {
                return;
            }
            $this->nameIsFree($group->employer, $name, $row->id);
            $row->forceFill(['name' => trim($name), 'monthly_cents' => $cents])->save();
            $this->record($by, $row, ['change' => 'changed', 'monthly_cents' => $cents, 'previous_monthly_cents' => $before]);
        });
    }

    /**
     * Puts people in a group, or back on the standard amount (null). All of them or nobody.
     *
     * @param  list<int>  $employeeIds
     * @return int how many moved
     */
    public function move(Employer $employer, array $employeeIds, ?EmployeeGroup $to, User $by): int
    {
        return $this->locked($employer, function () use ($employer, $employeeIds, $to, $by) {
            if ($to !== null && $this->fresh($to)->employer_id !== $employer->id) {
                throw new InvalidArgumentException(self::NOT_YOURS);
            }
            $ids = array_values(array_unique($employeeIds));
            $people = Employee::where('employer_id', $employer->id)->whereIn('id', $ids)->whereNull('left_at')->orderBy('id')->lockForUpdate()->get();
            if ($people->count() !== count($ids)) {
                throw new InvalidArgumentException(self::NOT_YOURS);
            }
            $moving = $people->where('employee_group_id', '!==', $to?->id);
            if ($moving->isNotEmpty()) {
                Employee::whereIn('id', $moving->pluck('id'))->update(['employee_group_id' => $to?->id]);
                AuditLog::record(AuditAction::EmployeeGroupChanged, $by, $to ?? $employer, ['change' => 'moved', 'employees' => $moving->count()]);
            }

            return $moving->count();
        });
    }

    public function archive(EmployeeGroup $group, User $by): void
    {
        $this->locked($group->employer, function () use ($group, $by) {
            $row = EmployeeGroup::whereKey($group->id)->lockForUpdate()->firstOrFail();
            if ($row->isArchived()) {
                return;
            }
            if ($row->employees()->whereNull('left_at')->exists()) {
                throw new InvalidArgumentException(self::NOT_EMPTY);
            }
            // Only people who left are still in it: if they come back, they get the standard amount.
            $row->employees()->update(['employee_group_id' => null]);
            $row->forceFill(['archived_at' => now()])->save();
            $this->record($by, $row, ['change' => 'archived']);
        });
    }

    public function restore(EmployeeGroup $group, User $by): void
    {
        $this->locked($group->employer, function () use ($group, $by) {
            $row = EmployeeGroup::whereKey($group->id)->lockForUpdate()->firstOrFail();
            if ($row->isArchived()) {
                $row->forceFill(['archived_at' => null])->save();
                $this->record($by, $row, ['change' => 'restored']);
            }
        });
    }

    private function locked(Employer $employer, Closure $do): mixed
    {
        return DB::transaction(function () use ($employer, $do) {
            Employer::whereKey($employer->id)->lockForUpdate()->firstOrFail();

            return $do();
        });
    }

    private function fresh(EmployeeGroup $group): EmployeeGroup
    {
        $row = EmployeeGroup::whereKey($group->id)->lockForUpdate()->firstOrFail();
        if ($row->isArchived()) {
            throw new InvalidArgumentException(self::ARCHIVED);
        }

        return $row;
    }

    /** "Interns" and "interns" are one name, on SQLite as on MySQL. */
    private function nameIsFree(Employer $employer, string $name, ?int $except = null): void
    {
        $taken = EmployeeGroup::where('employer_id', $employer->id)->when($except !== null, fn ($q) => $q->whereKeyNot($except))->lockForUpdate()->pluck('name')
            ->contains(fn (string $other) => mb_strtolower($other) === mb_strtolower(trim($name)));
        if ($taken) {
            throw new InvalidArgumentException(self::TAKEN);
        }
    }

    /** Numbers and fixed words: never the name. */
    private function record(User $by, EmployeeGroup $group, array $details): void
    {
        AuditLog::record(AuditAction::EmployeeGroupChanged, $by, $group, $details);
    }
}
