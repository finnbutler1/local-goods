<?php

namespace App\Services\Payroll;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A person's number in their employer's own payroll system (ADR 0065),
 * optional and typed by HR. The only writer of employees.payroll_number.
 *
 * Unique among an employer's current people (Employee::isCurrent). Someone
 * who left, or whose access was removed, may still hold the same one: HR
 * confirms, because the same person may be back as a new record. Every change
 * locks the employer first, so two people saving at once can't both take a
 * number. The number itself is never in the audit log or an error.
 */
class PayrollNumbers
{
    public const TAKEN = 'Someone else on your roster has this number. Nothing was saved.';

    public const FORMAT = 'Use up to 20 letters, digits or dashes, starting with a letter or a digit.';

    public const LOOKS_LIKE_SSN = 'That looks like a Social Security number. Never enter one here. Use the number your payroll system gave this person.';

    /**
     * Saves the number, or clears it when it is empty.
     *
     * @param  bool  $evenIfFormer  HR confirmed that a former employee has it
     *
     * @throws FormerEmployeeHasNumber when HR has to confirm first; nothing was saved
     * @throws InvalidArgumentException with the plain reason; nothing was saved
     */
    public function set(Employer $employer, Employee $employee, ?string $number, User $by, bool $evenIfFormer = false): bool
    {
        $number = self::clean($number);

        return DB::transaction(function () use ($employer, $employee, $number, $by, $evenIfFormer) {
            Employer::whereKey($employer->id)->lockForUpdate()->firstOrFail();
            $row = Employee::whereKey($employee->id)->where('employer_id', $employer->id)->lockForUpdate()->firstOrFail();
            if ($row->payroll_number === $number) {
                return false;
            }
            if ($number !== null) {
                $others = self::holders($employer->id, $number, $row->id);
                if ($others->contains->isCurrent()) {
                    throw new InvalidArgumentException(self::TAKEN);
                }
                if ($others->isNotEmpty() && ! $evenIfFormer) {
                    throw new FormerEmployeeHasNumber;
                }
            }
            $this->write($row, $number, $by);

            return true;
        });
    }

    /**
     * Someone is a current employee again. If another current person took their
     * number meanwhile, the one who is back loses it, and HR types it again.
     * Inside the caller's transaction, which already holds the employer's lock.
     */
    public function giveUpIfTaken(Employee $back, User $by): bool
    {
        if ($back->payroll_number === null || self::holders($back->employer_id, $back->payroll_number, $back->id)->doesntContain->isCurrent()) {
            return false;
        }
        $this->write($back, null, $by);

        return true;
    }

    /**
     * Clears the numbers of people who left, or whose access was removed, once
     * December 31 of the year after that has passed (DC time). HR still needs
     * them for that year's W-2s. Returns only how many. payroll-numbers:purge.
     *
     * A removed membership can be deleted before then (memberships:purge). With
     * no date left to read, the number stays while the person has a gift that
     * new, and goes after that.
     */
    public function clearOld(bool $dryRun = false): int
    {
        $today = now()->setTimezone(config('fraud.timezone'));
        $before = Carbon::create($today->year - (int) config('retention.payroll_number_years_after_leaving'), 1, 1, 0, 0, 0, $today->getTimezone())->utc();
        $access = fn (Query $q) => $q->selectRaw('1')->from('organization_memberships')->whereColumn('organization_memberships.user_id', 'employees.user_id')
            ->whereColumn('organization_memberships.organization_id', 'employees.employer_id')->where('organization_type', OrganizationMembership::TYPE_EMPLOYER)->where('role', Role::Employee->value);
        $old = fn () => Employee::whereNotNull('payroll_number')->where(fn (Builder $q) => $q->where('left_at', '<', $before)
            ->orWhere(fn (Builder $q) => $q->whereNull('left_at')->whereNotNull('user_id')
                ->whereNotExists(fn (Query $m) => $access($m)->where(fn (Query $m) => $m->whereNull('revoked_at')->orWhere('revoked_at', '>=', $before)))
                ->where(fn (Builder $q) => $q->whereExists($access)->orWhereDoesntHave('creditAllocations', fn (Builder $g) => $g->where('allocated_at', '>=', $before)))));
        if ($dryRun) {
            return $old()->count();
        }

        // Checked again in the update itself: someone may have come back since.
        return $old()->pluck('id')->chunk(500)->sum(fn (Collection $ids) => $old()->whereKey($ids->all())->update(['payroll_number' => null]));
    }

    /** @throws InvalidArgumentException */
    public static function clean(?string $number): ?string
    {
        $number = trim((string) $number);
        if ($number === '') {
            return null;
        }
        if (preg_match('/^\d{9}$/', str_replace(['-', ' '], '', $number)) === 1) {
            throw new InvalidArgumentException(self::LOOKS_LIKE_SSN);
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,19}$/D', $number) !== 1) {
            throw new InvalidArgumentException(self::FORMAT);
        }

        return $number;
    }

    /** Everyone else at this employer with the number, whatever its capitals. A locking read: it sees what was just saved. */
    private static function holders(int $employerId, string $number, int $except): Collection
    {
        return Employee::where('employer_id', $employerId)->whereKeyNot($except)
            ->whereRaw('LOWER(payroll_number) = ?', [strtolower($number)])->orderBy('id')->lockForUpdate()->get();
    }

    private function write(Employee $row, ?string $number, User $by): void
    {
        $change = match (true) {
            $number === null => 'cleared',
            $row->payroll_number === null => 'added',
            default => 'changed',
        };
        $row->forceFill(['payroll_number' => $number])->save();
        AuditLog::record(AuditAction::PayrollNumberChanged, $by, $row, ['change' => $change]);
    }
}
