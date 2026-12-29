<?php

namespace App\Console\Commands;

use App\Models\PayCode;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * How long do payments at a counter take (ADR 0059)? Read-only: it writes
 * nothing, never asks Stripe or the AI, and prints counts and seconds only,
 * never who paid or where. Seeded history is left out: nobody waited for it.
 */
class PaymentTimings extends Command
{
    /** Finn: more than about 10 seconds is slow. */
    public const SLOW_SECONDS = 10;

    protected $signature = 'payments:timings';

    protected $description = 'Read-only: how long the check and Confirm took for payments made with a pay code';

    public function handle(): int
    {
        $codes = PayCode::query()->join('redemptions', 'redemptions.id', '=', 'pay_codes.redemption_id')->where('pay_codes.status', PayCode::STATUS_USED)
            ->whereNotNull('pay_codes.used_at')->where('redemptions.scored_by', '!=', 'seed')->orderBy('pay_codes.id')->toBase()
            ->get(['pay_codes.used_at', 'pay_codes.looked_up_at', 'pay_codes.looked_up_by', 'pay_codes.check_ms', 'redemptions.created_at as saved_at', 'redemptions.scored_by']);

        // Marked when Confirm is pressed, saved when the check has answered. Both to the second, so each is right to about a second.
        $check = $codes->map(fn ($c) => (float) (strtotime($c->saved_at) - strtotime($c->used_at)));
        $confirm = $codes->whereNotNull('check_ms')->map(fn ($c) => $c->check_ms / 1000);

        $this->line("Payments made with a pay code: {$codes->count()}. The check didn't finish for {$codes->where('scored_by', 'fallback')->count()} of them, so they waited for a person.");
        $rows = [
            $this->row('The check (to about a second)', $check),
            $this->row('Confirm, start to finish', $confirm),
        ];
        foreach ([PayCode::BY_SCAN => 'Code opened to saved, scanned', PayCode::BY_TYPING => 'Code opened to saved, typed'] as $by => $label) {
            $rows[] = $this->row($label, $codes->where('looked_up_by', $by)->map(fn ($c) => (float) (strtotime($c->saved_at) - strtotime($c->looked_up_at))));
        }
        $this->table(['Seconds', 'Payments', 'Middle', '9 in 10 within', 'Slowest', 'Over '.self::SLOW_SECONDS], $rows);
        $this->line('Read-only: nothing was changed.');

        return self::SUCCESS;
    }

    /** @param Collection<int, float> $seconds */
    private function row(string $label, Collection $seconds): array
    {
        if ($seconds->isEmpty()) {
            return [$label, 0, '-', '-', '-', '-'];
        }
        $sorted = $seconds->sort()->values();
        $show = fn (float $s) => number_format($s, 1);

        return [$label, $sorted->count(), $show((float) $sorted->median()), $show($sorted[(int) ceil(0.9 * $sorted->count()) - 1]), $show($sorted->last()),
            $sorted->filter(fn (float $s) => $s > self::SLOW_SECONDS)->count()];
    }
}
