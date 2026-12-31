<?php

namespace App\Console\Commands;

use App\Services\Payroll\PayrollNumbers;
use Illuminate\Console\Command;

/**
 * Clears the payroll numbers of former employees after December 31 of the year
 * after they left (ADR 0065). Gifts, corrections and year-end totals stay.
 * Prints a count only, never a number or a person. Runs daily from the
 * scheduler; --dry-run only counts.
 */
class PurgePayrollNumbers extends Command
{
    protected $signature = 'payroll-numbers:purge
        {--dry-run : Only count what would be deleted}';

    protected $description = 'Clear former employees\' payroll numbers after the end of the year after they left';

    public function handle(PayrollNumbers $numbers): int
    {
        $count = $numbers->clearOld((bool) $this->option('dry-run'));
        $this->info(($this->option('dry-run') ? 'Would delete' : 'Deleted')." {$count} payroll number(s) of former employees.");

        return self::SUCCESS;
    }
}
