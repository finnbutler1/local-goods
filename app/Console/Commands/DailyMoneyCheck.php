<?php

namespace App\Console\Commands;

use App\Models\MoneyCheck;
use App\Models\SolvencyCheckRun;
use App\Services\Payments\OpenShortfalls;
use App\Services\Payments\StripeReconciliation;
use App\Services\Solvency\SolvencyCheck;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The daily money check (ADR 0051): the solvency check over the whole ledger
 * and reconciliation with Stripe, whatever the demo switch says. It only
 * reads and reports: it never writes to the ledger and never sends anything
 * to Stripe. The result is on Admin Home (MoneyCheck).
 *
 * Run by the scheduler every day at a fixed UTC time, and by the hour after
 * it with --if-needed, which does something only when today's hasn't
 * finished. The deploy hook runs --expect: on the first deploy only, it notes
 * when the 24 hours to the first warning start.
 */
class DailyMoneyCheck extends Command
{
    /** Hour in UTC, so the clock change in November never makes a gap of 25 hours. 5 or 6 AM in DC. */
    public const HOUR_UTC = 10;

    protected $signature = 'money:daily-check
        {--if-needed : Only when today\'s check was missed, crashed or could not finish}
        {--expect : Check nothing; only note, once, that daily checks are expected from now on}';

    protected $description = 'Check the whole ledger and Stripe against each other, and save the result (reads only; never changes the ledger)';

    public function handle(SolvencyCheck $solvency, StripeReconciliation $reconciliation): int
    {
        if ($this->option('expect')) {
            $this->info(MoneyCheck::expectFromNow() ? 'The first daily money check is expected within 24 hours.' : 'Daily money checks are already expected.');

            return self::SUCCESS;
        }
        if ($this->option('if-needed') && now()->utc()->hour < self::HOUR_UTC) {
            $this->info('Today\'s check is not due yet.');

            return self::SUCCESS;
        }

        $check = MoneyCheck::start();
        if ($check === null) {
            $this->info('Today\'s check has finished, or is running now.');

            return self::SUCCESS;
        }

        try {
            $run = SolvencyCheckRun::record($solvency->history(), SolvencyCheckRun::TRIGGER_DAILY);
            $report = $reconciliation->report();
            if ($report['error'] !== null) {
                $check->fail('Stripe could not be read: '.$report['error']);
                $this->warn('Not finished: Stripe could not be read. It is tried again within the hour.');

                return self::SUCCESS;
            }
            $good = $run->passed && $report['mismatches'] === [];
            $check->finish($good ? MoneyCheck::STATUS_PASSED : MoneyCheck::STATUS_FAILED, $report['complete'], $report['mismatches'],
                array_sum(OpenShortfalls::byChange()), $run->id);
        } catch (Throwable $e) {
            report($e);
            $check->fail('It stopped with an error ('.class_basename($e).'). The details are in the log.');
            $this->error('Not finished: '.class_basename($e).'. It is tried again within the hour.');

            return self::FAILURE;
        }

        if (! $good) {
            Log::critical('The daily money check found a problem; a person must look', ['solvency' => $run->passed, 'mismatches' => count($report['mismatches'])]);
        }
        $this->info(($good ? 'No problem found' : 'Found a problem').($report['complete'] ? '.' : ', and not everything could be checked.')
            .' Solvency: '.($run->passed ? 'pass' : 'fail').'. Differences with Stripe: '.count($report['mismatches']).'.');

        return self::SUCCESS;
    }
}
