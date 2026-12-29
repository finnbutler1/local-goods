<?php

namespace App\Console\Commands;

use App\Models\Employer;
use App\Models\Merchant;
use App\Services\Reports\AddingUp;
use Illuminate\Console\Command;

/** Do the figures on the pages and reports add up (ADR 0060)? Read-only: it writes nothing and never asks Stripe. It must stay so. */
class CheckReports extends Command
{
    protected $signature = 'reports:check';

    protected $description = 'Read-only: check that the figures on the pages and reports add up, and name any sum that does not';

    public function handle(): int
    {
        $problems = AddingUp::problems();
        $this->line('Checked both sums for '.Employer::count().' employers and '.Merchant::count().' shops, and for everything together.');
        foreach ($problems as $problem) {
            $this->error($problem);
        }
        $this->line($problems === [] ? 'Everything adds up.' : count($problems).' '.(count($problems) === 1 ? 'thing does' : 'things do').' not add up. Nothing was changed: a person must look.');
        $this->line('Read-only: nothing was changed.');

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
