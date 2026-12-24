<?php

namespace App\Console\Commands;

use App\Services\Payments\ReversalCheck;
use App\Services\Payments\StripeGatewayException;
use App\Support\Money;
use App\Support\StripeMode;
use Illuminate\Console\Command;

/**
 * Was a transfer reversal ever booked at the wrong amount (ADR 0051)?
 * Read-only: nothing is written to the database or to Stripe, and there is
 * no option to fix anything. Exit code 0: all match, 1: some don't, 2: it
 * couldn't check.
 */
class CheckReversals extends Command
{
    protected $signature = 'stripe:check-reversals';

    protected $description = 'Read-only: compare every transfer reversal in the ledger with Stripe';

    public function handle(ReversalCheck $check): int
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

        $this->line('Checked '.$result['checked'].' transfers and sweeps; '.$result['reversed'].' had money reversed.');
        foreach ($result['wrong'] as $wrong) {
            $this->warn($wrong['what'].' ('.$wrong['transfer'].'): Stripe '.Money::format($wrong['stripe_cents']).', ledger '.Money::format($wrong['ledger_cents']).'.');
            $this->line('  Proposed, NOT made: '.$wrong['proposal']);
        }
        $this->line($result['wrong'] === [] ? 'Every reversal is in the ledger at the amount Stripe shows.' : count($result['wrong']).' don\'t match.');
        $this->line('Read-only: nothing was changed.');

        return $result['wrong'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
