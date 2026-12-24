<?php

namespace App\Console\Commands;

use App\Services\Payments\AppRefundCheck;
use App\Services\Payments\StripeGatewayException;
use App\Support\Money;
use App\Support\StripeMode;
use Illuminate\Console\Command;

/**
 * Is a card refund the app sent stuck (ADR 0051): Stripe says one thing, our
 * records another? Read-only: nothing is written to the database or to
 * Stripe, and there is no option to fix anything. Exit code 0: none stuck,
 * 1: some are, 2: it couldn't check.
 */
class CheckAppRefunds extends Command
{
    protected $signature = 'stripe:check-app-refunds';

    protected $description = 'Read-only: find card refunds the app sent whose result in Stripe is not in our records';

    public function handle(AppRefundCheck $check): int
    {
        if (! StripeMode::active()) {
            $this->error('Stripe test mode is off on this server, so there is nothing to compare with. Nothing was checked.');

            return self::INVALID;
        }

        try {
            $result = $check->run();
        } catch (StripeGatewayException $e) {
            $this->error('Couldn\'t read Stripe, so this was not checked. '.$e->getMessage());

            return self::INVALID;
        }

        $this->line('Checked '.$result['checked'].' card refunds the app sent.');
        foreach ($result['stuck'] as $stuck) {
            $this->warn('Request #'.$stuck['correction'].', '.$stuck['purchase'].' ('.$stuck['employer'].'), '.Money::format($stuck['cents']).', refund '.$stuck['refund'].': '.$stuck['what']);
            $this->line('  Proposed, NOT made: '.$stuck['proposal']);
        }
        $this->line($result['stuck'] === [] ? 'None is stuck.' : count($result['stuck']).' stuck.');
        $this->line('Read-only: nothing was changed.');

        return $result['stuck'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
