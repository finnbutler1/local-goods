<?php

namespace App\Services\Reports;

use App\Enums\Occasion;
use App\Enums\OrganizationKind;
use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Services\EmployerMetrics;
use App\Support\ParticipatingEmployees;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The employer's impact report (ADR 0060). Everything about spending comes
 * from EmployerSpending: held back until enough people have spent, and never
 * about fewer than 5. What the employer did itself (bought, gave out, was
 * refunded) is live. No shop is named.
 */
final class EmployerReport
{
    /** An unfinished period of a building inside a sandbox: only the daily wait is skipped. */
    public const INSTANT_BUILDING = 'So far, updated right away because this is a demo with fictional people. It still shows only what at least 5 residents spent together. On the real site it also updates at most once a day.';

    /** Why a small building has nothing to show, for a landlord who asks. */
    public const SMALL_BUILDING = 'Nobody spent, or fewer than 5 residents did. We keep that to ourselves on purpose: with so few people, a total could tell you what one neighbor bought.';

    /** Months in the "by month" bars. */
    private const MONTHS = 6;

    private EmployerSpending $spending;

    private Measures $measures;

    /** Whose report it is: an employer's, or a residential building's with its own words and three more figures (ADR 0062). */
    private OrganizationKind $kind;

    public function __construct(private Employer $employer, private bool $showFees, ?Carbon $now = null)
    {
        $this->spending = new EmployerSpending($employer, $now);
        $this->measures = Measures::employer($employer);
        $this->kind = $employer->organizationKind();
    }

    /** @return list<Period> */
    public function choices(): array
    {
        return Period::choices($this->first(), $this->spending->now(), $this->spending->opensOnDay);
    }

    /** The employer's first ledger line: nothing can have been spent before it. */
    private function first(): ?Carbon
    {
        $first = DB::table('credit_ledger_entries')->where('employer_id', $this->employer->id)->min('created_at');

        return $first === null ? null : Carbon::parse($first, 'UTC');
    }

    public function for(Period $period, string $honesty): Report
    {
        $now = $this->spending->now();
        $end = $period->end()->min($now->copy()->addSecond());
        ['rows' => $rows, 'left_out' => $leftOut] = $this->rows($period);

        return new Report($this->kind->label().' report', $this->employer->name, $period, Report::spendingSummary($rows, $period->isOpen($now), $leftOut, $this->kind->person()), $this->status($period), $honesty, array_values(array_filter([
            $this->glance($period, $end, $rows, $leftOut),
            $this->participation($period, $end, $rows),
            $this->categories($period),
            $this->occasions($period, $end),
            $this->change($period, $rows),
            $this->months($period),
            $this->whereCreditsAre($period, $end),
            $this->fees($period),
        ])));
    }

    /**
     * The payments that may be counted, and the finished months left out
     * because nobody, or fewer than 5 people, spent. Never says which.
     *
     * @return array{rows: Collection, left_out: list<string>}
     */
    private function rows(Period $period): array
    {
        $months = collect($period->months())->filter(fn (Carbon $m) => $m->lte($this->spending->now()));

        return [
            'rows' => $months->flatMap(fn (Carbon $m) => $this->spending->month($m)['rows']),
            'left_out' => $months->filter(fn (Carbon $m) => $this->spending->isOpen($m) && $this->spending->month($m)['rows']->isEmpty())->map->format('F')->values()->all(),
        ];
    }

    private function status(Period $period): string
    {
        if ($period->isOpen($this->spending->now())) {
            return Report::finished($period);
        }
        if ($this->spending->instant) {
            return $this->kind === OrganizationKind::Building ? self::INSTANT_BUILDING : Report::INSTANT;
        }
        $latest = collect($period->months())->map(fn (Carbon $m) => $this->spending->month($m))->last(fn (array $m) => $m['updated'] !== null);
        $done = collect($period->months())->filter(fn (Carbon $m) => $this->spending->isOpen($m))->map->format('F');
        $complete = 'Complete from '.$period->opensOn()->format('F j, Y').'.';
        $soFar = $done->isEmpty() ? '' : 'Counts all of '.$done->implode(' and ').'. ';

        return $latest === null
            ? $soFar.($done->isEmpty() ? "This {$period->unit()}'s spending" : 'The rest')." isn't ready to show yet: it needs enough people first, to help keep each person's spending private. {$complete}"
            : $soFar.'Updated on '.$latest['updated']->format('F j, Y').', counting payments through '.$latest['through']->copy()->subDay()->format('F j')
                .". Not live, on purpose: it updates at most once a day, after at least 5 more people have spent, to help keep each person's spending private. {$complete}";
    }

    private function glance(Period $period, Carbon $end, Collection $rows, array $leftOut): array
    {
        $before = $this->measures->credits($period->start);
        $after = $this->measures->credits($end);
        $in = fn (string $figure) => $after[$figure] - $before[$figure];
        $why = $leftOut === [] ? null : 'Leaves out '.implode(' and ', $leftOut).': nobody spent, or fewer than 5 people did.';

        return Report::section('Money at a glance', 'figures', [
            Report::line('Credits bought', Report::MONEY, $in(Measures::BOUGHT)),
            Report::line('Given to '.$this->kind->people(), Report::MONEY, $in(Measures::GIVEN)),
            Report::line('Spending through Local Goods', Report::MONEY, $rows->isEmpty() ? null : (int) $rows->sum('cents'),
                $this->tooSmall($period, $rows) ?? $why ?? ($rows->isEmpty() ? 'Not enough people have spent to show it yet.' : 'Payments that cleared, less refunds by shops, with any sales tax.')),
            $this->paidToShops($period, $rows),
            ($back = $in(Measures::REFUNDED)) === 0 ? null : Report::line('Refunded to you', Report::MONEY, $back, Measures::meaning(Measures::REFUNDED)),
        ]);
    }

    private function participation(Period $period, Carbon $end, Collection $rows): array
    {
        $payments = $rows->where('refund', false);
        $given = $this->givenPeople($end);
        if ($rows->isEmpty()) {
            return Report::section('Participation', 'figures', [Report::line(ucfirst($this->kind->people()).' given credits so far', Report::COUNT, $given)], $this->tooSmall($period, $rows) ?? 'Nothing to show about spending: nobody spent, or fewer than 5 people have.');
        }
        $people = SmallGroups::people($rows);

        return Report::section('Participation', 'figures', [
            Report::line(ucfirst($this->kind->people()).' who spent', Report::COUNT, $people, 'Out of '.number_format($given).' given credits by then'.($given > 0 ? ' ('.round(100 * $people / $given).'%).' : '.')),
            Report::line('Payments', Report::COUNT, $payments->count(), 'In person and to go. One refunded later still counts.'),
            Report::line('Local shops used', Report::COUNT, $payments->pluck('merchant_id')->unique()->count(), 'How many, never which.'),
        ]);
    }

    private function givenPeople(Carbon $end): int
    {
        return DB::table('credit_allocations')->where('employer_id', $this->employer->id)->where('allocated_at', '<', $end->copy()->utc())->distinct()->count('employee_id');
    }

    /** Finished periods only. A quarter adds up its months, and a kind one of them had to hide goes to Other. */
    private function categories(Period $period): ?array
    {
        if (! $period->isOpen($this->spending->now())) {
            return null;
        }
        $months = array_map(fn (Carbon $m) => $this->spending->month($m)['rows'], $period->months());
        $lines = array_map(fn (array $c) => Report::line($c['label'], Report::MONEY, $c['cents'], $c['label'] === 'Other' ? Report::OTHER : null), EmployerMetrics::categories($months));

        return Report::section('Spending by kind of shop', 'bars', $lines, $lines === [] ? 'Nothing to show: no spending, or too few people to split it.' : null);
    }

    /** A building whose spending is hidden, not only waiting for the next update: why, in one friendly sentence. */
    private function tooSmall(Period $period, Collection $rows): ?string
    {
        return $this->kind === OrganizationKind::Building && $rows->isEmpty() && ($this->spending->instant || $period->isOpen($this->spending->now())) ? self::SMALL_BUILDING : null;
    }

    /** A building only: the part of what is shown as spent that shops had been paid by the 5th, or null while it can't be shown. */
    private function paidToShops(Period $period, Collection $rows): ?array
    {
        if ($this->kind !== OrganizationKind::Building) {
            return null;
        }
        $cents = $this->paidCents($period, $rows);

        return Report::line('Paid to shops', Report::MONEY, $cents, match (true) {
            $cents !== null => 'Of that spending, what the shops had been paid by the 5th of the next month. It doesn\'t change after that.',
            ! $period->isOpen($this->spending->now()) => 'Shown when the '.$period->unit().' is finished, on '.$period->opensOn()->format('F j, Y').'.',
            default => 'Too few people\'s payments to show it.',
        });
    }

    private function paidCents(Period $period, Collection $rows): ?int
    {
        if ($rows->isEmpty() || ! $period->isOpen($this->spending->now())) {
            return null;
        }
        $months = collect($period->months())->map(fn (Carbon $m) => [$m, $this->spending->month($m)['rows']])->filter(fn (array $m) => $m[1]->isNotEmpty())
            ->map(fn (array $m) => PaidToShops::ofMonth($m[1], $m[0]));

        return $months->contains(fn (?int $cents) => $cents === null) ? null : (int) $months->sum();
    }

    /** A building only: what it gave, by occasion. A credit isn't followed after it is given, so never what was spent by occasion. */
    private function occasions(Period $period, Carbon $end): ?array
    {
        if ($this->kind !== OrganizationKind::Building) {
            return null;
        }
        $given = DB::table('credit_allocations')->where('employer_id', $this->employer->id)->where('allocated_at', '>=', $period->start->copy()->utc())->where('allocated_at', '<', $end->copy()->utc())
            ->groupBy('occasion')->selectRaw('occasion, COUNT(*) as gifts, SUM(amount_cents) as cents')->get()->keyBy('occasion');
        $lines = collect($this->kind->occasions())->filter(fn (Occasion $o) => $given->has($o->value))
            ->map(fn (Occasion $o) => Report::line($o->label(), Report::MONEY, (int) $given[$o->value]->cents, Report::counted((int) $given[$o->value]->gifts, 'gift')))->values()->all();

        return Report::section('Credits given, by occasion', 'bars', $lines, $lines === [] ? 'No credits were given.' : 'What you gave, not what was spent: all of a resident\'s credits sit in one wallet, so nobody can say which gift paid for what.');
    }

    /**
     * The report's own figures for one period, for a manager's buildings side
     * by side (AllBuildings). Exactly what for() shows; null = not shown there.
     *
     * @return array{bought: int, given: int, spent: ?int, paid: ?int, spenders: ?int, given_people: int, remaining: int, not_given: int, left_out: list<string>, parts: list<Collection>}
     */
    public function figures(Period $period): array
    {
        $end = $period->end()->min($this->spending->now()->addSecond());
        ['rows' => $rows, 'left_out' => $leftOut] = $this->rows($period);
        $before = $this->measures->credits($period->start);
        $after = $this->measures->credits($end);
        $where = collect($this->whereCreditsAre($period, $end)['lines'])->pluck('value', 'label');

        return [
            'bought' => $after[Measures::BOUGHT] - $before[Measures::BOUGHT], 'given' => $after[Measures::GIVEN] - $before[Measures::GIVEN],
            'spent' => $rows->isEmpty() ? null : (int) $rows->sum('cents'), 'paid' => $this->paidCents($period, $rows),
            'spenders' => $rows->isEmpty() ? null : SmallGroups::people($rows), 'given_people' => $this->givenPeople($end),
            'remaining' => (int) $where['Still with '.$this->kind->people().', or not shown yet'], 'not_given' => (int) $where['Not given out'], 'left_out' => $leftOut,
            'parts' => $period->isOpen($this->spending->now()) ? array_map(fn (Carbon $m) => $this->spending->month($m)['rows'], $period->months()) : [],
        ];
    }

    /**
     * The newest finished month in one sentence, for the top of Building Home:
     * exactly what for() shows for it, or why there is no figure. Null before
     * the first month is finished.
     *
     * @return array{period: Period, shown: bool, text: string}|null
     */
    public function latestMonth(): ?array
    {
        $period = collect($this->choices())->first(fn (Period $p) => ! $p->quarter && $p->isOpen($this->spending->now()));
        if ($period === null) {
            return null;
        }
        $rows = $this->rows($period)['rows'];
        if ($rows->isEmpty()) {
            return ['period' => $period, 'shown' => false, 'text' => "There is no spending figure for {$period->label()}. ".self::SMALL_BUILDING];
        }
        $shops = $rows->where('refund', false)->pluck('merchant_id')->unique()->count();

        return ['period' => $period, 'shown' => true, 'text' => "In {$period->label()}, ".number_format(SmallGroups::people($rows)).' of '.Report::counted($this->givenPeople($period->end()), $this->kind->person())
            .' spent '.Report::dollars((int) $rows->sum('cents')).($rows->contains('refund', true) ? ' after refunds' : '').' at '.Report::counted($shops, 'independent shop').'.'];
    }

    private function change(Period $period, Collection $rows): ?array
    {
        if (! $period->isOpen($this->spending->now())) {
            return null;
        }
        $previous = $period->previous();
        if ($previous->end()->gt($this->first() ?? $this->spending->now())) {
            ['rows' => $before, 'left_out' => $leftOut] = $this->rows($previous);
        } else {
            return Report::nothingEarlier($period);
        }
        if ($rows->isEmpty() || $before->isEmpty() || $leftOut !== [] || $this->rows($period)['left_out'] !== []) {
            return Report::section("Change from {$previous->label()}", 'table', [], 'Nothing to compare: one of the two has no spending to show.');
        }

        return Report::section("Change from {$previous->label()}", 'table', [
            Report::line('Spending through Local Goods', Report::TEXT, Report::change((int) $rows->sum('cents'), (int) $before->sum('cents'), SmallGroups::people($before))),
            Report::line(ucfirst($this->kind->people()).' who spent', Report::TEXT, self::people(SmallGroups::people($rows), SmallGroups::people($before))),
        ]);
    }

    private static function people(int $now, int $before): string
    {
        return number_format($now).', from '.number_format($before);
    }

    private function months(Period $period): ?array
    {
        $last = Period::month($period->end()->subDay());
        $months = collect(range(self::MONTHS - 1, 0))->map(fn (int $back) => $last->start->copy()->subMonths($back))
            ->filter(fn (Carbon $m) => $this->spending->isOpen($m))->map(fn (Carbon $m) => [$m, $this->spending->month($m)['rows']]);
        $months = $months->skipUntil(fn (array $m) => $m[1]->isNotEmpty())->values();

        return $months->count() < 2 ? null : Report::section('Spending by month', 'bars', $months->map(fn (array $m) => Report::line($m[0]->format('F Y'), Report::MONEY, $m[1]->isEmpty() ? null : (int) $m[1]->sum('cents'),
            $m[1]->isEmpty() ? 'Nobody spent, or fewer than 5 people did.' : null))->all(), 'Finished months.');
    }

    /** Both sides add up to what was bought (Measures::BOUGHT_SUM), with what can't be shown inside "with employees". */
    private function whereCreditsAre(Period $period, Carbon $end): array
    {
        $credits = $this->measures->credits($end);
        $spent = null;   // stays null, "Not shown", while no month's spending can be shown: never $0.00
        for ($month = Period::month($this->first() ?? $end)->start; $month->lt($end); $month = $month->copy()->addMonth()) {
            $rows = $this->spending->month($month)['rows'];
            $spent = $rows->isEmpty() ? $spent : $spent + (int) $rows->sum('cents');
        }
        $missing = $credits[Measures::SHORT_OPEN] + $credits[Measures::SHORT_COVERED];
        // Credit that just came back is "not shown yet", like the payment it came from.
        $credits[Measures::NOT_GIVEN] -= (new ReturnedCredit($this->employer, $end, $this->spending))->heldBackCents;
        $rest = $credits[Measures::BOUGHT] + $missing - (int) $spent - $credits[Measures::NOT_GIVEN] - $credits[Measures::REFUNDED] - $credits[Measures::REFUND_ON_ITS_WAY];
        $if = fn (string $figure, string $label) => $credits[$figure] === 0 ? null : Report::line($label, Report::MONEY, $credits[$figure], Measures::meaning($figure));

        return Report::section('Where all your credits are, '.($period->isOpen($this->spending->now()) ? 'at the end of '.$period->label() : 'now'), 'table', [
            Report::line('Credits bought, in all', Report::MONEY, $credits[Measures::BOUGHT]),
            $if(Measures::SHORT_OPEN, 'Plus: still missing'),
            $if(Measures::SHORT_COVERED, 'Plus: covered by Local Goods'),
            Report::line('Spent, as far as it can be shown', Report::MONEY, $spent, $spent === null ? 'Nobody spent, or too few people did to show it. If anything was spent, it is in the next line.' : null),
            Report::line('Still with '.$this->kind->people().', or not shown yet', Report::MONEY, $rest, 'Credits in wallets, payments waiting for a person, and spending or returned credit too recent, or by too few people, to show.'),
            Report::line('Not given out', Report::MONEY, $credits[Measures::NOT_GIVEN], 'With credit returned from payments that were not approved, once an update shows it.'),
            $if(Measures::REFUNDED, 'Refunded to you'),
            $if(Measures::REFUND_ON_ITS_WAY, 'Refund on its way to you'),
            $if(Measures::SHORT_COLLECTED, 'Of what was refunded: made up by you later'),
        ], $credits[Measures::SHORT_OPEN] > 0 ? 'Some money went back to your card for credits already given out. Until that is settled, giving new credits is paused.' : null);
    }

    private function fees(Period $period): ?array
    {
        $paid = CreditPurchase::where('employer_id', $this->employer->id)->whereIn('status', CreditPurchase::PAID_STATUSES)
            ->where('purchased_at', '>=', $period->start->copy()->utc())->where('purchased_at', '<', $period->end()->utc())->get();
        $cents = (int) $paid->sum(fn (CreditPurchase $p) => $p->feeCents());

        return ! $this->showFees || $cents === 0 ? null : Report::section('Local Goods fees', 'table', [
            Report::line('Fees paid with your purchases', Report::MONEY, $cents, 'On top of the credits, and not in any figure above.'),
            $this->kind === OrganizationKind::Building ? null : Report::line('Participating employees in '.$this->countedMonth($period)->format('F Y'), Report::COUNT, ParticipatingEmployees::inMonth($this->employer, $this->countedMonth($period)),
                'Employees who received credits that month. The fee is worked out from it.'),
        ]);
    }

    /** The fee of a month's first purchase counts the month before. */
    private function countedMonth(Period $period): Carbon
    {
        return Period::month($period->end()->subDay())->previous()->start;
    }
}
