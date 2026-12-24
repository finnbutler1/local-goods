<?php

namespace App\Console\Commands;

use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Services\Payments\OpenShortfalls;
use App\Services\Payments\StripeCredits;
use App\Support\Money;
use Illuminate\Console\Command;

/**
 * Which employers have bought both simulated credits and credits paid for
 * through Stripe (ADR 0051)? For those, simulated credits never settle what
 * Stripe took. Read-only: it writes nothing and never asks Stripe. Having
 * both is not a fault, so the exit code is 0 either way.
 */
class CheckMixedCredits extends Command
{
    protected $signature = 'credits:check-mixed';

    protected $description = 'Read-only: list employers with both simulated credits and credits bought through Stripe';

    public function handle(): int
    {
        $bought = CreditPurchase::whereIn('status', CreditPurchase::PAID_STATUSES)->groupBy('employer_id', 'status')
            ->selectRaw('employer_id, status, SUM(amount_cents) as cents')->get()->groupBy('employer_id');
        $both = $bought->filter(fn ($kinds) => $kinds->count() > 1);

        $this->line('Checked '.$bought->count().' employers that have bought credits; '.$both->count().' have both kinds.');
        if ($both->isNotEmpty()) {
            $this->table(['Employer', 'Bought, simulated', 'Bought through Stripe', 'Stripe credits not used yet', 'Not given out (both kinds)', 'Open shortfall'],
                Employer::whereKey($both->keys())->orderBy('id')->get()->map(fn (Employer $employer) => [
                    '#'.$employer->id.' '.$employer->name,
                    Money::format((int) $both[$employer->id]->firstWhere('status', CreditPurchase::STATUS_SIMULATED)->cents),
                    Money::format((int) $both[$employer->id]->firstWhere('status', CreditPurchase::STATUS_PAID)->cents),
                    Money::format(StripeCredits::leftCents($employer->id)),
                    Money::format($employer->balanceCents()),
                    Money::format(OpenShortfalls::forEmployer($employer->id)),
                ])->all());
        }
        $this->line('Read-only: nothing was changed.');

        return self::SUCCESS;
    }
}
