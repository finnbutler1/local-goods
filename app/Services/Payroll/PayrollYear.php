<?php

namespace App\Services\Payroll;

use App\Models\CreditAllocation;
use App\Models\Employee;
use App\Models\Employer;
use App\Support\Money;
use App\Support\PayrollTax;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The year-end summary (ADR 0065): for each person, the credits given in one
 * calendar year (DC time), who covers the tax as it is recorded now, and
 * repayments that weren't cancelled, each on its own. To compare with
 * payroll's records, never the W-2 amount. Unlike the payroll file, it shows
 * what is true today, so a later correction changes it.
 *
 * A mistake or a changed choice never changes the credits total, and a
 * cancelled correction has no effect. Never what anyone spent or has left.
 */
final class PayrollYear
{
    public const NOT_THE_W2 = 'Not the W-2 amount. Payroll\'s own records are what count. With gross-up, wages are higher than the credits shown here.';

    public const HEADERS = ['Year (DC time)', 'Payroll number', 'Employee', 'Local Goods number', 'Gifts', 'Credits given', 'Credits: tax comes out of the employee\'s pay',
        'Credits: employer covers the tax (gross-up)', 'Credits: who covers the tax not recorded', 'Repaid in the same year', 'Repaid in a later year', 'Note'];

    /** The amounts, in the order of HEADERS. */
    public const AMOUNTS = ['credits', 'employee', 'employer', 'none', 'repaid', 'repaid_later'];

    private const EMPTY = ['gifts' => 0, 'credits' => 0, 'employee' => 0, 'employer' => 0, 'none' => 0, 'repaid' => 0, 'repaid_later' => 0];

    /** @var array<int, array<string, int>> by employee id, in order; everyone given credits that year, also who left since */
    public readonly array $people;

    public function __construct(public readonly Employer $employer, public readonly int $year)
    {
        if ($employer->isBuilding()) {
            throw new LogicException('A building has no year-end summary for payroll.');
        }
        $people = [];
        DB::transaction(function () use (&$people) {   // every gift and its corrections from one moment
            $this->gifts()->chunkById(1000, function (Collection $gifts) use (&$people) {
                foreach (GiftTax::of($gifts) as $gift) {
                    $row = $people[$gift->gift->employee_id] ?? self::EMPTY;
                    $cents = $gift->gift->amount_cents;
                    $row['gifts']++;
                    $row['credits'] += $cents;
                    $row[$gift->cover()?->value ?? 'none'] += $cents;
                    $repaid = $gift->repaidCents();
                    $sameYear = $repaid === 0 ? 0 : $gift->repaidSameYearCents();
                    $row['repaid'] += $sameYear;
                    $row['repaid_later'] += $repaid - $sameYear;
                    $people[$gift->gift->employee_id] = $row;
                }
            });
        });
        ksort($people);
        $this->people = $people;
    }

    /** @return list<int> the years with gifts, and this one, newest first */
    public static function choices(Employer $employer): array
    {
        $zone = config('fraud.timezone');
        $first = CreditAllocation::where('employer_id', $employer->id)->min('allocated_at');
        $now = now()->setTimezone($zone)->year;

        return range($now, $first === null ? $now : min($now, Carbon::parse($first, 'UTC')->setTimezone($zone)->year));
    }

    /** In January, last year's: that is when W-2s are due. */
    public static function usual(Employer $employer): int
    {
        $now = now()->setTimezone(config('fraud.timezone'));

        return $now->month === 1 && in_array($now->year - 1, self::choices($employer), true) ? $now->year - 1 : $now->year;
    }

    public function isOver(): bool
    {
        return now()->setTimezone(config('fraud.timezone'))->year > $this->year;
    }

    /** @return array<string, int> */
    public function totals(): array
    {
        return array_map(fn (string $key) => array_sum(array_column($this->people, $key)), array_combine(array_keys(self::EMPTY), array_keys(self::EMPTY)));
    }

    /**
     * Some of the people, or all, with their employee record.
     *
     * @return list<array{person: Employee, sums: array<string, int>}>
     */
    public function rows(int $skip = 0, ?int $take = null): array
    {
        $some = array_slice($this->people, $skip, $take, true);
        $records = collect(array_keys($some))->chunk(500)
            ->flatMap(fn (Collection $ids) => Employee::where('employer_id', $this->employer->id)->whereKey($ids->all())->get())->keyBy('id');

        return array_map(fn (int $id, array $sums) => ['person' => $records[$id], 'sums' => $sums], array_keys($some), $some);
    }

    /** One row for each person. No total row: an import could count it as a person. */
    public function file(): array
    {
        return array_map(fn (array $row) => [(string) $this->year, (string) $row['person']->payroll_number, $row['person']->initials(), $row['person']->publicNumber(), (string) $row['sums']['gifts'],
            ...array_map(fn (string $key) => Money::toDollars($row['sums'][$key]), self::AMOUNTS), self::NOT_THE_W2.' '.PayrollTax::NOTICE.'.'], $this->rows());
    }

    private function gifts(): Builder
    {
        $first = Carbon::create($this->year, 1, 1, 0, 0, 0, config('fraud.timezone'));

        return CreditAllocation::where('employer_id', $this->employer->id)->where('allocated_at', '>=', $first->copy()->utc())->where('allocated_at', '<', $first->copy()->addYear()->utc());
    }
}
