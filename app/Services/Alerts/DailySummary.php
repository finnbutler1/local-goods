<?php

namespace App\Services\Alerts;

use App\Enums\AlertKind;
use App\Enums\EmailSendStatus;
use App\Mail\AlertEmail;
use App\Models\AlertProblem;
use App\Models\AlertSend;
use App\Models\AppError;
use App\Models\Correction;
use App\Models\EmailSend;
use App\Models\MerchantPayout;
use App\Models\MoneyCheck;
use App\Models\OperatingSweep;
use App\Models\Redemption;
use App\Support\WaitingForAPerson;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;
use Throwable;

/**
 * The daily summary (ADR 0055): what is still open, what waits for a person,
 * smaller problems, and what works. Counts from stored data only. "All clear"
 * only when every count was read and is zero, and "Working" lists only what
 * was seen to be fine.
 */
class DailySummary
{
    private const PLACES_SHOWN = 3;

    private const STUCK_AFTER_MINUTES = 60;

    /** @var list<string> what could not be read */
    private array $unread = [];

    public function __construct(private AlertProblems $problems) {}

    public function write(CarbonImmutable $dc): AlertEmail
    {
        $this->unread = array_map(fn (string $kind) => lcfirst(AlertKind::from($kind)->title()), $this->problems->unread);
        // After a missed day, everything since the last one, up to a week.
        $last = AlertSend::where('kind', AlertSend::SUMMARY)->where('status', AlertSend::SENT)->max('sent_at');
        $last = $last === null ? null : CarbonImmutable::parse($last, 'UTC');
        $since = $last !== null && $last->lt(now()->subHours(26)) ? $last->max(now()->subWeek()) : CarbonImmutable::now()->subDay();

        $open = AlertProblem::open()->orderBy('first_seen_at')->orderBy('id')->get();
        $waiting = $this->read('what waits for a person', fn () => $this->waiting(), ['payments' => 0, 'refunds' => 0, 'lines' => []]);
        $smaller = $this->smaller($since);
        $problems = count(array_filter($smaller, fn ($item) => $item['wrong'])) + count(array_unique($this->unread));

        $sections = [];
        foreach ($open as $i => $p) {
            $sections[] = ['heading' => $i === 0 ? 'Still open' : null, 'link' => route($p->kind->routeName()), 'lines' => array_values(array_filter([
                $p->kind->title().'. Open since '.AlertWriter::time($p->first_seen_at).'.',
                $p->place === null ? null : 'Where: '.$p->place.'.',
                'What to do: '.$p->kind->whatToDo(),
            ]))];
        }
        if ($waiting['lines'] !== []) {
            $sections[] = ['heading' => 'Waiting for a person', 'lines' => $waiting['lines'], 'link' => route($waiting['payments'] > 0 || $waiting['refunds'] === 0 ? 'bid-admin.dashboard' : 'bid-admin.corrections')];
        }
        $lines = array_column($smaller, 'line');
        if ($this->unread !== []) {
            $lines[] = 'Could not be checked this time: '.implode('; ', array_unique($this->unread)).'.';
        }
        $sections[] = ['heading' => 'Smaller problems', 'lines' => $lines, 'link' => route('admin.alerts')];
        if (($working = $this->working()) !== []) {
            $sections[] = ['heading' => 'Working', 'lines' => $working, 'link' => null];
        }

        return new AlertEmail('Daily summary, '.$dc->format('D, M j').': '.self::subject($open->count(), $waiting['payments'], $waiting['refunds'], $problems),
            $since->gt(now()->subHours(25)) ? 'The last 24 hours at Local Goods.' : 'Local Goods since '.AlertWriter::time($since).'.', $sections);
    }

    /** What most needs a person, or "all clear" when nothing does. */
    public static function subject(int $open, int $payments, int $refunds, int $smaller): string
    {
        $count = fn (int $n, string $what) => $n.' '.Str::plural($what, $n);
        $waiting = array_filter([$payments > 0 ? $count($payments, 'payment') : null, $refunds > 0 ? $count($refunds, 'refund request') : null]);

        return match (true) {
            $open > 0 => $count($open, 'urgent problem').' open',
            $waiting !== [] => implode(' and ', $waiting).' waiting',
            $smaller > 0 => $count($smaller, 'smaller problem'),
            default => 'all clear',
        };
    }

    /** @return array{payments: int, refunds: int, lines: list<string>} */
    private function waiting(): array
    {
        $all = WaitingForAPerson::summary();
        $days = $all['overdue_days'];
        $late = ['held' => Redemption::where('status', Redemption::STATUS_UNDER_REVIEW)->where('created_at', '<', now()->subDays($days))->count(),
            'refunds' => Correction::where('status', Correction::STATUS_REQUESTED)->where('created_at', '<', now()->subDays($days))->count()];
        $line = fn (string $what, string $key) => $what.': '.($all[$key] === 0 ? 'none waiting' : $all[$key].' waiting'.($late[$key] === 0 ? '' : ', '
            .($late[$key] === $all[$key] ? ($all[$key] === 1 ? 'for' : 'all') : $late[$key].' of them').($late[$key] === $all[$key] && $all[$key] === 1 ? '' : ' for')." more than {$days} days")).'.';

        // Overdue ones first.
        $lines = ['held' => $line('Payments', 'held'), 'refunds' => $line('Refund requests', 'refunds')];

        return ['payments' => $all['held'], 'refunds' => $all['refunds'], 'lines' => array_values($late['held'] === 0 && $late['refunds'] > 0 ? array_reverse($lines) : $lines)];
    }

    /** @return list<array{wrong: bool, line: string}> */
    private function smaller(CarbonImmutable $since): array
    {
        $plain = fn (string $what, int $n, string $after = '') => ['wrong' => $n > 0, 'line' => $what.': '.($n === 0 ? 'none.' : $n.'.'.$after)];

        return array_values(array_filter([
            $this->read('app errors', fn () => $this->errors($since)),
            $this->read('messages from Stripe', fn () => $plain('Messages from Stripe that failed', (int) AppError::whereIn('kind', [AlertFile::WEBHOOK, AlertFile::CLASH])->where('period_start', '>=', $since)->sum('count'))),
            $this->read('fraud checks', function () use ($since, $plain) {
                $n = Redemption::where('scored_by', 'fallback')->where('created_at', '>=', $since)->count();

                return $plain('Fraud checks that did not finish', $n, $n === 1 ? ' That payment was held for a person.' : ' Those payments were held for a person.');
            }),
            $this->read('emails', fn () => $plain('Emails that failed', EmailSend::where('status', EmailSendStatus::Failed)->where('created_at', '>=', $since)->count())),
            $this->read('scheduled commands', function () use ($since, $plain) {
                $rows = AppError::where('kind', AlertFile::SCHEDULED)->where('period_start', '>=', $since)->get();

                return $plain('Scheduled commands that failed', (int) $rows->sum('count'), ' '.$rows->pluck('place')->unique()->take(self::PLACES_SHOWN)->implode(', ').'.');
            }),
            $this->read('payouts and refunds', fn () => $plain('Stuck payouts or refunds', $this->stuck(), ' Open Reconciliation and Corrections.')),
            $this->read('the Daily Check', fn () => $this->incompleteCheck()),
        ]));
    }

    /** @return array{wrong: bool, line: string} */
    private function errors(CarbonImmutable $since): array
    {
        $rows = AppError::where('kind', AlertFile::APP_ERROR)->where('period_start', '>=', $since)->get();
        if ($rows->isEmpty()) {
            return ['wrong' => false, 'line' => 'App errors: none.'];
        }
        $kinds = $rows->groupBy('fingerprint')->sortByDesc(fn ($same) => $same->sum('count'));
        $more = AppError::where('kind', AlertFile::FULL)->where('period_start', '>=', $since)->exists();
        $places = $kinds->take(self::PLACES_SHOWN)->map(fn ($same) => $same->first()->place.($same->first()->route === null ? '' : ', page '.$same->first()->route))->implode('; ');

        return ['wrong' => true, 'line' => 'App errors: '.($more ? 'at least ' : '').$rows->sum('count').', of '.$kinds->count().' '.Str::plural('kind', $kinds->count()).'. '.$places.'.'
            .($more ? ' There were too many to count them all.' : '')];
    }

    private function stuck(): int
    {
        $long = now()->subMinutes(self::STUCK_AFTER_MINUTES);

        return MerchantPayout::where(fn ($q) => $q->where('status', MerchantPayout::STATUS_FAILED)->orWhere(fn ($q) => $q->where('status', MerchantPayout::STATUS_PENDING)->where('updated_at', '<', $long)))->count()
            + Correction::where(fn ($q) => $q->where('status', Correction::STATUS_FAILED)->orWhere(fn ($q) => $q->where('status', Correction::STATUS_PROCESSING)->where('updated_at', '<', $long)))->count()
            + OperatingSweep::where('status', OperatingSweep::STATUS_PENDING)->where('updated_at', '<', $long)->count();
    }

    /** Only when it isn't already an urgent problem: today's run stopped, or it couldn't read everything. */
    private function incompleteCheck(): ?array
    {
        $newest = MoneyCheck::where('status', '!=', MoneyCheck::STATUS_EXPECTED)->latest('ran_on')->latest('id')->first();

        return match (true) {
            $newest?->status === MoneyCheck::STATUS_ERROR => ['wrong' => true, 'line' => 'The newest Daily Check could not finish. It is tried again every hour.'],
            $newest !== null && $newest->isFinished() && ! $newest->fully_checked => ['wrong' => true, 'line' => 'The newest Daily Check could not check everything. See Reconciliation.'],
            default => null,
        };
    }

    /** @return list<string> only what is fine */
    private function working(): array
    {
        return $this->read('what works', function () {
            $check = MoneyCheck::latestFinished();
            $good = $check !== null && $check->status === MoneyCheck::STATUS_PASSED && $check->fully_checked && ! MoneyCheck::isOverdue()
                && $check->id === MoneyCheck::where('status', '!=', MoneyCheck::STATUS_EXPECTED)->latest('ran_on')->latest('id')->value('id');

            // This is only ever written by the scheduler's own run.
            return array_values(array_filter([$good ? 'Daily Check: finished '.AlertWriter::time($check->finished_at).', no problem found.' : null, 'Scheduler: running.']));
        }, []);
    }

    private function read(string $what, Closure $read, mixed $otherwise = null): mixed
    {
        try {
            return $read();
        } catch (Throwable $e) {
            report($e);
            $this->unread[] = $what;

            return $otherwise;
        }
    }
}
