<?php

namespace App\Console\Commands;

use App\Services\Payments\RefundCheck;
use App\Services\Payments\StripeGatewayException;
use App\Support\Money;
use App\Support\StripeMode;
use Illuminate\Console\Command;

/**
 * Was a payment refunded in the Stripe Dashboard without the ledger knowing
 * (ADR 0051)? Read-only: nothing is written to the database or to Stripe,
 * and there is no option to fix anything. Exit code 0: all match, 1: some
 * don't, 2: it couldn't check.
 */
class CheckRefunds extends Command
{
    protected $signature = 'stripe:check-refunds';

    protected $description = 'Read-only: compare every refund made in the Stripe Dashboard with the ledger';

    public function handle(RefundCheck $check): int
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

        $this->line('Checked '.$result['payments'].' card payments; Stripe has '.$result['refunds'].' refunds of them made in its Dashboard.');
        $this->line('Not compared here: '.$result['app'].' refunds the app made, and '.$result['elsewhere'].' of payments not recorded here (another environment, or never credited).');
        foreach ($result['wrong'] as $wrong) {
            $this->warn($wrong['what'].': refund '.$wrong['refund'].($wrong['made'] ? ' made '.$wrong['made'] : '').': Stripe '.Money::format($wrong['stripe_cents']).', ledger '.Money::format($wrong['ledger_cents']).'.');
            $this->line('  Proposed, NOT made: '.$wrong['proposal']);
        }
        $this->line($result['wrong'] === [] ? 'Every one is in the ledger at the amount Stripe shows.' : count($result['wrong']).' don\'t match.');
        $this->line('Read-only: nothing was changed.');

        return $result['wrong'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
