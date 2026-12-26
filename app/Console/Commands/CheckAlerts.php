<?php

namespace App\Console\Commands;

use App\Models\AlertProblem;
use App\Services\Alerts\AlertProblems;
use App\Services\Alerts\AlertSender;
use App\Services\Alerts\AlertState;
use App\Services\Alerts\ErrorCounts;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Alerts (ADR 0055), every five minutes from the scheduler: save what requests
 * wrote to the local file, look for problems, send what is due. Never calls
 * Stripe or the AI and never writes to the ledger. A step that fails doesn't
 * stop the next one. Prints counts only.
 *
 * The deploy hook runs --deployed: it only notes the time, so /health gives
 * the scheduler a few minutes to start before calling it late.
 */
class CheckAlerts extends Command
{
    protected $signature = 'alerts:check
        {--deployed : Check nothing; only note that a deploy or settings change is under way}';

    protected $description = 'Look for problems and send alert emails that are due (reads only; never changes the ledger)';

    public function handle(ErrorCounts $errors, AlertProblems $problems, AlertSender $sender): int
    {
        if ($this->option('deployed')) {
            AlertState::set(AlertState::DEPLOYED, CarbonImmutable::now());
            $this->info('Noted the deploy for alerts.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ([AlertState::ran(...), $errors->save(...), $problems->update(...), $sender->sendDue(...)] as $step) {
            try {
                $step();
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }
        $this->info('Alerts checked. Open problems: '.rescue(fn () => AlertProblem::open()->count(), 'unknown', false).'. Alert emails: '.(AlertSender::on() ? 'on' : 'off').'.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
