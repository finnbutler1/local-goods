<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Enums\Occasion;
use App\Enums\TaxCover;
use App\Exceptions\EmployeeCantReceive;
use App\Exceptions\EmployeeOptedOut;
use App\Models\CreditAllocation;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Payments\OpenShortfalls;
use App\Services\Payroll\GiftTax;
use App\Support\Money;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * "Repeat last month" (ADR 0061): who got a monthly gift last month, with
 * today's amount for each. Worked out each time, never stored: nothing is
 * scheduled, no card is charged and nobody gets anything until HR approves.
 *
 * Approval is all or nothing. It works the list out again under the
 * employer's lock and gives only if it is exactly the list HR saw, so two HR
 * admins approving at once give the gifts once. The amounts are never taken
 * from the form. Nothing here reads what anyone spent or has left.
 */
class MonthlyGifts
{
    /** Got one last month: ticked for HR. */
    public const REPEAT = 'repeat';

    /** Never got a monthly gift. Not ticked: HR decides (Finn, 2026-12-30). */
    public const NEW = 'new';

    /** Got one before, but not last month. Not ticked either. */
    public const SKIPPED = 'skipped';

    /** This month's gift is already theirs. */
    public const DONE = 'done';

    public const LEFT = 'left';

    public const OPTED_OUT = 'opted-out';

    public const NO_ACCESS = 'no-access';

    public const CAN_RECEIVE = [self::REPEAT, self::NEW, self::SKIPPED];

    public const CHANGED = 'Something changed since you opened this list, so nobody was given anything. Look at the new list and approve again.';

    public const NOBODY = 'Tick at least one person.';

    public const NO_CHOICE = 'Choose who covers the payroll tax. Nobody was given anything.';

    public const NOT_YET = 'You can approve this from the 1st of that month. Nobody was given anything.';

    public function __construct(private CreditLedger $ledger) {}

    /** The first moment of the month containing $at, in DC time. */
    public static function monthOf(Carbon $at): Carbon
    {
        return $at->copy()->setTimezone(config('fraud.timezone'))->startOfMonth();
    }

    /**
     * `last_cover`: who covered the tax on last month's gifts, if it was the same for all of them (ADR 0065). HR confirms it.
     *
     * @return array{month: Carbon, last: Carbon, last_cover: ?TaxCover, open: bool, balance: int, budget_left: ?int, seen: string,
     *     rows: list<array{employee: Employee, status: string, cents: int, last_cents: ?int}>}
     */
    public function plan(Employer $employer, Carbon $month): array
    {
        $month = self::monthOf($month);
        $last = $month->copy()->subMonthNoOverflow();
        $gave = $this->given($employer, $last);
        $done = $this->given($employer, $month);
        $before = CreditAllocation::where('employer_id', $employer->id)->where($this->monthly(...))
            ->where('allocated_at', '<', $last->copy()->utc())->distinct()->pluck('employee_id')->flip();

        $people = $employer->employees()->with('group')->orderBy('id')->get()->each->setRelation('employer', $employer);
        $receiving = $employer->employees()->receivingCredits()->pluck('id')->flip();

        $rows = [];
        foreach ($people as $person) {
            $status = match (true) {
                isset($done[$person->id]) => self::DONE,
                $person->hasLeft() => self::LEFT,
                $person->hasOptedOutOfCredits() => self::OPTED_OUT,
                ! $receiving->has($person->id) => self::NO_ACCESS,
                isset($gave[$person->id]) => self::REPEAT,
                $before->has($person->id) => self::SKIPPED,
                default => self::NEW,
            };
            // Someone who left before last month is no part of this month.
            if ($status === self::LEFT && ! isset($gave[$person->id])) {
                continue;
            }
            $rows[] = ['employee' => $person, 'status' => $status, 'cents' => $done[$person->id] ?? $person->monthlyCents(), 'last_cents' => $gave[$person->id] ?? null];
        }

        $plan = [
            'month' => $month, 'last' => $last, 'last_cover' => $this->lastCover($employer, $last), 'open' => now()->gte($month),
            'balance' => $employer->readyCents(), 'budget_left' => EmployerProgram::remainingBudgetCents($employer, $month->copy()->utc()),
            'rows' => $rows,
        ];

        return $plan + ['seen' => $this->fingerprint($employer, $plan)];
    }

    /**
     * Gives the ticked people this month's amount: all of them, or nobody.
     *
     * @param  list<int>  $employeeIds  who HR ticked
     * @param  string  $seen  the plan's fingerprint when HR looked
     * @param  ?Closure(list<CreditAllocation>): void  $whenGiven  runs last, inside the transaction (FormAttempt::finish)
     * @return list<CreditAllocation>
     *
     * @throws InvalidArgumentException with the plain reason; nothing was given
     */
    public function approve(Employer $employer, string $month, array $employeeIds, string $seen, User $by, ?Closure $whenGiven = null, ?TaxCover $taxCover = null): array
    {
        if ($employeeIds === []) {
            throw new InvalidArgumentException(self::NOBODY);
        }
        if ($taxCover === null && ! $employer->isBuilding()) {
            throw new InvalidArgumentException(self::NO_CHOICE);
        }
        $now = now();
        if ($month !== self::monthOf($now)->format('Y-m')) {
            throw new InvalidArgumentException($month > self::monthOf($now)->format('Y-m') ? self::NOT_YET : self::CHANGED);
        }

        try {
            return DB::transaction(function () use ($employer, $employeeIds, $seen, $by, $now, $whenGiven, $taxCover) {
                // Every gift, purchase, group and leaving waits for the employer; an opt-out for the person. Locks before any plain read (ADR 0048).
                $locked = Employer::whereKey($employer->id)->lockForUpdate()->firstOrFail();
                Employee::where('employer_id', $locked->id)->orderBy('id')->lockForUpdate()->get();

                $plan = $this->plan($locked, $now);
                $ready = collect($plan['rows'])->whereIn('status', self::CAN_RECEIVE)->keyBy(fn (array $row) => $row['employee']->id);
                $chosen = $ready->only($employeeIds);
                if (! hash_equals($plan['seen'], $seen) || $chosen->count() !== count(array_unique($employeeIds))) {
                    throw new InvalidArgumentException(self::CHANGED);
                }

                $gifts = $this->ledger->allocateEach($locked, $chosen->map(fn (array $row) => [$row['employee'], $row['cents']])->values()->all(), Occasion::Monthly, $now, $taxCover);
                $amounts = $chosen->pluck('cents')->unique();
                AuditLog::record(AuditAction::CreditsGiven, $by, $locked, ['employees' => count($gifts), 'total_cents' => (int) $chosen->sum('cents'), 'occasion' => Occasion::Monthly->value]
                    + ($amounts->count() === 1 ? ['each_cents' => $amounts->first()] : []) + ($taxCover === null ? [] : ['tax_cover' => $taxCover->value]));
                $whenGiven && $whenGiven($gifts);

                return $gifts;
            });
        } catch (EmployeeOptedOut|EmployeeCantReceive) {
            throw new InvalidArgumentException(self::CHANGED);
        }
    }

    /**
     * What each person got as a monthly gift in that month.
     *
     * @return array<int, int> employee id => cents
     */
    private function given(Employer $employer, Carbon $month): array
    {
        [$start, $end] = EmployerProgram::month($month);

        return CreditAllocation::where('employer_id', $employer->id)->where($this->monthly(...))
            ->where('allocated_at', '>=', $start)->where('allocated_at', '<', $end)
            ->groupBy('employee_id')->selectRaw('employee_id, SUM(amount_cents) as cents')->pluck('cents', 'employee_id')->map(fn ($cents) => (int) $cents)->all();
    }

    /** The one choice behind all of that month's monthly gifts, as corrected since; null when it was mixed or not recorded. */
    private function lastCover(Employer $employer, Carbon $month): ?TaxCover
    {
        if ($employer->isBuilding()) {
            return null;
        }
        [$start, $end] = EmployerProgram::month($month);
        $gifts = CreditAllocation::where('employer_id', $employer->id)->where($this->monthly(...))
            ->where('allocated_at', '>=', $start)->where('allocated_at', '<', $end)->orderBy('id')->get();
        $covers = GiftTax::of($gifts)->map(fn (GiftTax $gift) => $gift->cover()?->value)->unique();

        return $covers->count() === 1 && $covers->first() !== null ? TaxCover::from($covers->first()) : null;
    }

    /** The oldest gifts have no occasion: they were the monthly allowance. */
    private function monthly($query): void
    {
        $query->where('occasion', Occasion::Monthly->value)->orWhereNull('occasion');
    }

    /** Scrambled with APP_KEY: everything on the page that could change what an approval means. */
    private function fingerprint(Employer $employer, array $plan): string
    {
        return hash_hmac('sha256', json_encode(['monthly-gifts', $employer->id, $plan['month']->format('Y-m'), $plan['balance'], $plan['budget_left'], OpenShortfalls::forEmployer($employer->id),
            array_map(fn (array $row) => [$row['employee']->id, $row['status'], $row['cents']], $plan['rows'])], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** "$6,000.00": what the ticked rows add up to. */
    public static function total(array $rows, string ...$statuses): int
    {
        return (int) collect($rows)->whereIn('status', $statuses)->sum('cents');
    }

    public static function shortOf(int $total, int $available): ?string
    {
        return $total > $available ? Money::format($total - $available) : null;
    }
}
