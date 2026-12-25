<?php

namespace App\Console\Commands;

use App\Models\CreditPurchase;
use App\Support\Money;
use Illuminate\Console\Command;

/**
 * Do any purchases share a reference (ADR 0052)? Until then the number was
 * worked out before the employer was locked, so two purchases at the same
 * moment could get the same one, and the payment page finds a purchase by
 * its reference. Read-only: it writes nothing and never asks Stripe. Exit
 * code 1 when one employer has a shared reference. Two employers with the
 * same initials may share one: the page looks only at the employer's own.
 */
class CheckPurchaseReferences extends Command
{
    protected $signature = 'purchases:check-references';

    protected $description = 'Read-only: list credit purchases that share a reference';

    public function handle(): int
    {
        // Compared in PHP: MySQL would also call "a-1" and "A-1" the same.
        $shared = CreditPurchase::orderBy('id')->get(['id', 'employer_id', 'reference', 'amount_cents', 'status', 'created_at'])
            ->groupBy(fn (CreditPurchase $p) => 'x'.$p->reference)->filter(fn ($same) => $same->count() > 1);
        $sameEmployer = $shared->flatMap(fn ($same) => $same->groupBy('employer_id')->filter(fn ($own) => $own->count() > 1)->flatten(1));

        $this->line('Checked '.CreditPurchase::count().' credit purchases.');
        $this->line($sameEmployer->isEmpty() ? 'No employer has two purchases with the same reference.'
            : 'Purchases that share a reference with another purchase of the same employer: '.$sameEmployer->count().'.');
        if ($sameEmployer->isNotEmpty()) {
            $this->table(['Purchase', 'Employer', 'Reference', 'Credits', 'Status', 'Made (UTC)'], $sameEmployer->map(fn (CreditPurchase $p) => [
                '#'.$p->id, '#'.$p->employer_id, $p->reference, Money::format($p->amount_cents), $p->status, (string) $p->created_at,
            ])->all());
        }
        $across = $shared->filter(fn ($same) => $same->pluck('employer_id')->unique()->count() > 1)->count();
        if ($across > 0) {
            $this->line("References used by more than one employer: {$across}. That is not a fault.");
        }
        $this->line('Read-only: nothing was changed.');

        return $sameEmployer->isEmpty() ? self::SUCCESS : self::FAILURE;
    }
}
