<?php

namespace App\Console\Commands;

use App\Enums\EmailSendStatus;
use App\Services\Reviews\ReviewReminders;
use App\Support\EmailDelivery;
use Illuminate\Console\Command;

/** Run by the scheduler every five minutes (ADR 0059). Only reads and sends; prints counts, never a name or address. */
class RemindReviewers extends Command
{
    protected $signature = 'payments:remind-reviewers';

    protected $description = 'Email the people who decide that payments are waiting (never decides one)';

    public function handle(ReviewReminders $reminders): int
    {
        if (! EmailDelivery::active()) {
            $this->info('Email is off: nobody was reminded.');

            return self::SUCCESS;
        }
        $counts = $reminders->send();
        $this->info($counts === [] ? 'No reminder was due.' : 'Reminders: '.collect($counts)->map(fn ($n, $status) => "{$n} ".EmailSendStatus::from($status)->label())->implode(', ').'.');

        return self::SUCCESS;
    }
}
