<?php

namespace App\Console\Commands;

use App\Models\DemoActivityAction;
use App\Models\Redemption;
use App\Services\Fraud\FraudVerdict;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * How many past payments would have waited for a person under an automatic
 * payment limit (ADR 0053)? Only payments Redemption Fraud Detection cleared
 * by itself: seeded history was never scored, and one the AI held waited
 * anyway. Read-only: it writes nothing, never asks Stripe or the AI, and
 * prints counts and totals only, never who paid or where.
 *
 * The 24-hour total is worked out as the rule would: per employee, the
 * payments that would still have cleared without a person in the 24 hours
 * before, at any merchant and either way of paying, plus this one. One that
 * would have waited uses up no room.
 */
class PreviewPaymentLimits extends Command
{
    /** Exactly at a limit can still clear; one cent over waits. */
    public const SINGLE_CENTS = [2500, 5000, 7500, 10000];

    public const DAILY_CENTS = [5000, 7500, 10000, 15000];

    private const DAY_SECONDS = 24 * 60 * 60;

    protected $signature = 'payments:limit-preview';

    protected $description = 'Read-only: count the past AI-cleared payments that an automatic limit would have held';

    public function handle(): int
    {
        $payments = $this->payments();
        $demo = $payments->where('demo', true)->count();

        $this->line('Payments the AI cleared by itself: '.$payments->count().', '.Money::format((int) $payments->sum('cents')).' in total.');
        $this->line("Made by demo activity: {$demo}. Everything else: ".($payments->count() - $demo).'.');
        $this->line('Left out: seeded history, and payments the AI held.');

        if ($payments->isEmpty()) {
            $this->line('Read-only: nothing was changed.');

            return self::SUCCESS;
        }

        $days = $payments->unique('day')->count();
        $this->line('From '.$payments->first()['day'].' to '.$payments->last()['day']." (DC time), {$days} ".($days === 1 ? 'day' : 'days').' with at least one of them.');

        $this->newLine();
        $this->line('1. One payment over the limit waits for a person:');
        $this->table(['Limit', 'Would wait', 'Share', 'Amount', 'Demo activity', 'Everything else'], array_map(function (int $single) use ($payments) {
            $waiting = $this->waiting($payments, $single);
            $demo = $waiting->where('demo', true)->count();

            return [Money::format($single), $waiting->count(), $this->share($waiting->count(), $payments->count()),
                Money::format((int) $waiting->sum('cents')), $demo, $waiting->count() - $demo];
        }, self::SINGLE_CENTS));

        $this->line('2. With a total per employee in any 24 hours as well:');
        $rows = [];
        foreach (self::SINGLE_CENTS as $single) {
            $alone = $this->waiting($payments, $single)->count();
            foreach (array_filter(self::DAILY_CENTS, fn (int $daily) => $daily >= $single) as $daily) {
                $waiting = $this->waiting($payments, $single, $daily);
                $rows[] = [Money::format($single), Money::format($daily), $waiting->count() - $alone, $waiting->count(), $this->share($waiting->count(), $payments->count()),
                    number_format($waiting->count() / $days, 1), $waiting->countBy('day')->max() ?? 0];
            }
        }
        $this->table(['One payment', '24 hours', 'Extra waiting', 'All waiting', 'Share', 'Average a day', 'Busiest day'], $rows);

        $this->line('The average is over the days with at least one payment the AI cleared.');
        $this->line('Read-only: nothing was changed.');

        return self::SUCCESS;
    }

    /** @return Collection<int, array{employee: int, cents: int, at: int, day: string, demo: bool}> oldest first */
    private function payments(): Collection
    {
        $demo = DemoActivityAction::where('kind', DemoActivityAction::KIND_REDEMPTION)->whereNotNull('redemption_id')->pluck('redemption_id')->flip();

        // By the AI's own answer, not the status: a payment only a limit held was still cleared by the AI.
        return Redemption::where('ai_decision', FraudVerdict::CLEAR)->whereNotIn('scored_by', ['seed', 'fallback'])
            ->orderBy('created_at')->orderBy('id')->toBase()->get(['id', 'employee_id', 'amount_cents', 'created_at'])
            ->map(function (object $row) use ($demo) {
                $at = Carbon::parse($row->created_at);

                return ['employee' => (int) $row->employee_id, 'cents' => (int) $row->amount_cents, 'at' => $at->getTimestamp(),
                    'day' => $at->setTimezone(config('fraud.timezone'))->toDateString(), 'demo' => $demo->has($row->id)];
            });
    }

    /** The payments that would have waited. */
    private function waiting(Collection $payments, int $single, ?int $daily = null): Collection
    {
        $cleared = [];

        return $payments->filter(function (array $p) use (&$cleared, $single, $daily) {
            $recent = array_filter($cleared[$p['employee']] ?? [], fn (array $c) => $c['at'] > $p['at'] - self::DAY_SECONDS);
            $waits = $p['cents'] > $single || ($daily !== null && array_sum(array_column($recent, 'cents')) + $p['cents'] > $daily);
            $cleared[$p['employee']] = $waits ? $recent : [...$recent, $p];

            return $waits;
        });
    }

    private function share(int $part, int $whole): string
    {
        return number_format(100 * $part / $whole, 1).'%';
    }
}
