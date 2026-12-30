<?php

namespace App\Exceptions;

use App\Models\Employee;
use InvalidArgumentException;

/**
 * A credit allocation refused because the person left, or because their access
 * was removed and they couldn't reach the credits (ADR 0061). Shown as it is,
 * like EmployeeOptedOut.
 */
class EmployeeCantReceive extends InvalidArgumentException
{
    /** Null when $employee may be given credits. */
    public static function reason(Employee $employee): ?self
    {
        return match (true) {
            $employee->hasLeft() => new self($employee->publicLabel().($employee->employer?->isBuilding() ? ' has moved out' : ' has left').', so nothing was given or charged.'),
            $employee->isCutOff() => new self($employee->publicLabel().' has no access to their wallet, so nothing was given or charged. Invite them again first.'),
            default => null,
        };
    }
}
