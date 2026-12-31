<?php

namespace App\Support;

use App\Enums\TaxCover;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use LogicException;

/**
 * What a gift of credits may cost an employer in federal payroll tax (ADR
 * 0065). An estimate, not tax advice: it changes nothing anyone is charged,
 * and Local Goods never collects, files or pays this tax. Rates come from
 * config/payroll_tax.php only. Not DC sales tax, which is SalesTax.
 *
 * Integer cents and basis points. Each tax is rounded half up to the cent for
 * one person, then multiplied by the number of people, as payroll would.
 */
final class PayrollTax
{
    public const NOTICE = 'Estimate, not tax advice';

    /** HR's own rates can't be higher than this: a gross-up needs the rates to stay well under 100%. */
    public const MAX_OTHER_BPS = 2000;

    /** When credits count as wages. Only "given" is built, and it isn't confirmed by a CPA. */
    public static function wagesWhen(): string
    {
        $when = config('payroll_tax.wages_when');
        if ($when !== 'given') {
            throw new LogicException('config payroll_tax.wages_when can only be "given": payroll by spending date would show HR when each person spent (ADR 0065).');
        }

        return $when;
    }

    /**
     * The rates for the calendar year (DC time) of $at. With no block for that
     * year, the newest one before it (or else the oldest), and `current` is false.
     *
     * @return array{year: int, current: bool, checked_on: string, social_security_bps: int, social_security_limit_cents: int, medicare_bps: int,
     *     extra_medicare_bps: int, extra_medicare_over_cents: int, income_tax_bps: int, sources: list<array{name: string, url: string}>}
     */
    public static function rates(?Carbon $at = null): array
    {
        $year = self::day($at)->year;
        $years = config('payroll_tax.years');
        ksort($years);
        $before = array_filter(array_keys($years), fn (int $known) => $known <= $year);
        $use = $before === [] ? array_key_first($years) : max($before);

        return ['year' => $use, 'current' => $use === $year] + $years[$use];
    }

    /** Why the rates need a look, in one sentence; null = nothing to do. */
    public static function outOfDate(?Carbon $at = null): ?string
    {
        $day = self::day($at);
        $rates = self::rates($at);
        if (! $rates['current']) {
            return "There are no {$day->year} payroll tax rates yet. Estimates use {$rates['year']}'s.";
        }
        $checked = Carbon::createFromFormat('!Y-m-d', $rates['checked_on'], $day->getTimezone());

        return $day->gte($checked->copy()->addMonthsNoOverflow((int) config('payroll_tax.recheck_after_months')))
            ? "The {$rates['year']} payroll tax rates were last checked on {$checked->format('F j, Y')}."
            : null;
    }

    /**
     * One gift of $cents to each of $people.
     *
     * @param  int  $otherEmployerBps  HR's own rate for another tax the employer pays
     * @param  int  $otherEmployeeBps  HR's own rate for another tax taken from pay
     * @param  bool  $overLimit  this person is already over the Social Security limit
     * @param  bool  $highEarner  and over the $200,000 where the extra Medicare tax starts
     * @return array{credits: int, wages: int, employee_tax: int, employer_tax: int, extra: int, total: int}
     *                                                                                                       `extra` is what payroll adds to cover the employee's tax (0 unless the employer covers it)
     */
    public static function estimate(int $cents, TaxCover $cover, int $people = 1, ?Carbon $at = null, int $otherEmployerBps = 0, int $otherEmployeeBps = 0, bool $overLimit = false, bool $highEarner = false): array
    {
        if ($cents < 0 || $people < 0) {
            throw new InvalidArgumentException('A gift and a number of people can\'t be below zero.');
        }
        foreach ([$otherEmployerBps, $otherEmployeeBps] as $bps) {
            if ($bps < 0 || $bps > self::MAX_OTHER_BPS) {
                throw new InvalidArgumentException('Another rate must be between 0% and '.(self::MAX_OTHER_BPS / 100).'%.');
            }
        }
        self::wagesWhen();
        $rates = self::rates($at);

        $social = $overLimit ? 0 : $rates['social_security_bps'];
        $fromEmployee = [$rates['income_tax_bps'], $social, $rates['medicare_bps'], $highEarner ? $rates['extra_medicare_bps'] : 0, $otherEmployeeBps];
        $fromEmployer = [$social, $rates['medicare_bps'], $otherEmployerBps];

        // Publication 15-A, section 7: divide what they should receive by 1 less the employee's rates.
        $wages = $cover === TaxCover::Employee ? $cents : self::divide($cents * 10000, 10000 - array_sum($fromEmployee));
        $employerTax = self::sum($wages, $fromEmployer);
        $extra = $wages - $cents;

        return array_map(fn (int $each) => $each * $people, [
            'credits' => $cents,
            'wages' => $wages,
            'employee_tax' => $cover === TaxCover::Employee ? self::sum($wages, $fromEmployee) : 0,
            'employer_tax' => $employerTax,
            'extra' => $extra,
            'total' => $cents + $extra + $employerTax,
        ]);
    }

    /** @param  list<int>  $rates */
    private static function sum(int $wages, array $rates): int
    {
        return array_sum(array_map(fn (int $bps) => self::divide($wages * $bps, 10000), $rates));
    }

    /** Rounded half up. */
    private static function divide(int $amount, int $by): int
    {
        return intdiv(2 * $amount + $by, 2 * $by);
    }

    private static function day(?Carbon $at): Carbon
    {
        return ($at ?? now())->copy()->setTimezone(config('fraud.timezone'));
    }
}
