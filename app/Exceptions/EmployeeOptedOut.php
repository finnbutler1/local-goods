<?php

namespace App\Exceptions;

use App\Models\Employee;
use InvalidArgumentException;

/**
 * A credit allocation refused because the employee chose to stop receiving
 * credits (ADR 0046). An InvalidArgumentException, so every caller that
 * already shows a refused allocation's message shows this one too.
 */
class EmployeeOptedOut extends InvalidArgumentException
{
    public static function for(Employee $employee): self
    {
        return new self($employee->publicLabel().' has chosen not to receive credits, so nothing was given or charged.');
    }
}
