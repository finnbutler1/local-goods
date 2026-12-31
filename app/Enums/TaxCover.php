<?php

namespace App\Enums;

/**
 * Who covers the employee's payroll tax on a gift (ADR 0065). HR's choice,
 * recorded for payroll only: it never changes the gift, what the employer is
 * charged or the ledger. Never sent to either AI.
 */
enum TaxCover: string
{
    /** The tax comes out of the employee's regular pay. */
    case Employee = 'employee';

    /** The employer pays it on top, as extra wages ("gross-up"). */
    case Employer = 'employer';

    public function label(): string
    {
        return $this === self::Employee ? 'Tax comes out of the employee\'s pay' : 'Employer covers the tax (gross-up)';
    }

    /** For a table or the payroll file. */
    public function short(): string
    {
        return $this === self::Employee ? 'Employee' : 'Employer (gross-up)';
    }
}
