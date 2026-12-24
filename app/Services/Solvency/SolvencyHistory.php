<?php

namespace App\Services\Solvency;

/**
 * The result of replaying the whole ledger (ADR 0033): how many lines and
 * moments were checked, over what dates, the position at the end, and
 * every window of time in which the rule failed (from, to, the worst
 * moment and the accounts below zero then). A window with no "to" is
 * still open at the end of the history.
 */
final readonly class SolvencyHistory
{
    /**
     * @param  list<array{from: string, to: ?string, problem: ?string, worst_cents: int, worst_at: string, accounts: list<string>}>  $windows
     * @param  list<string>  $mismatches  from SolvencyCheck::recordsAgree()
     * @param  list<array<string, mixed>>  $settled  like $windows: shortfalls a refund made in Stripe left, each settled since (ADR 0051)
     */
    public function __construct(
        public int $entries,
        public int $moments,
        public ?string $firstEntryAt,
        public ?string $lastEntryAt,
        public SolvencyPosition $final,
        public array $windows,
        public int $failedMoments,
        public array $mismatches,
        public int $durationMs,
        public array $settled = [],
    ) {}

    /** Solvent and balanced at every moment, Stripe floor held, records agree. The only exception is a shortfall from a refund made in Stripe that has been settled: see $settled. */
    public function passed(): bool
    {
        return $this->windows === [] && $this->mismatches === [];
    }

    public function firstFailure(): ?array
    {
        return $this->windows[0] ?? null;
    }

    /** Said wherever a pass is shown, so "pass" never claims the money was always there when it wasn't. */
    public static function settledSentence(int $times): string
    {
        return ($times === 1 ? 'Once, money was' : $times.' times, money was').' short because of a refund or dispute in Stripe. '.($times === 1 ? 'It is' : 'Each is').' settled now.';
    }

    /** One plain sentence: what was checked and what was found. */
    public function summary(): string
    {
        $checked = number_format($this->entries).' ledger '.($this->entries === 1 ? 'entry' : 'entries').' at '.number_format($this->moments).' '.($this->moments === 1 ? 'moment' : 'moments');

        if ($this->passed()) {
            return 'Pass: '.$checked.($this->settled === [] ? ', every moment solvent and every cent accounted for.'
                : ', every cent accounted for. '.self::settledSentence(count($this->settled)));
        }

        $first = $this->firstFailure();

        return 'Fail: '.$checked.'. '.($first !== null
            ? 'First failed at '.$first['from'].' UTC: '.$first['problem'].'. '.count($this->windows).' '.(count($this->windows) === 1 ? 'window' : 'windows').', '.$this->failedMoments.' failing '.($this->failedMoments === 1 ? 'moment' : 'moments').'.'
            : '').implode(' ', $this->mismatches);
    }
}
