<?php

namespace App\Services\Payroll;

use App\Enums\Occasion;
use App\Enums\PayrollCorrectionKind;
use App\Enums\TaxCover;
use App\Models\CreditAllocation;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\PayrollCorrection;
use App\Support\Money;
use App\Support\PayrollTax;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use LogicException;

/**
 * The gifts and corrections of some days, both included, in DC time (ADR
 * 0065): the Payroll & Tax page and the payroll file. A gift is in the days it
 * was given, with the choice made then; a correction is in the days it was
 * recorded. So the file for days that are over stays the same, except that a
 * payroll number can be added or cleared.
 *
 * Reads gifts and what HR recorded about them. Never a payment, a balance or
 * credits that came back: those would show what someone spent.
 */
final class PayrollPeriod
{
    public const HEADERS = ['Row', 'Payroll number', 'Employee', 'Local Goods number', 'Date (DC time)', 'Gift number', 'Gift date (DC time)', 'Occasion', 'Credits given',
        'Already given as credits', 'Who covers the tax', 'What to do about the tax', 'Correction', 'Repaid outside Local Goods', 'Note'];

    public const DONT_PAY_AGAIN = 'Already given as credits. Add to taxable wages; don\'t pay this amount again in cash.';

    public const GROSS_UP = 'Add both the credits and the extra pay to taxable wages. The extra pay goes to the employee\'s taxes. Don\'t pay either one out in cash.';

    private const FROM_PAY = 'Take the tax from the employee\'s regular pay.';

    /** Gifts, corrections or people read at a time: a large employer's year never sits in memory whole. */
    private const BATCH = 250;

    public function __construct(public readonly Employer $employer, public readonly Carbon $from, public readonly Carbon $to)
    {
        if ($employer->isBuilding()) {
            throw new LogicException('A building has no payroll file.');
        }
    }

    /** Two calendar days in DC, both included. */
    public static function days(Employer $employer, string $from, string $to): self
    {
        $zone = config('fraud.timezone');

        return new self($employer, Carbon::createFromFormat('!Y-m-d', $from, $zone)->startOfDay(), Carbon::createFromFormat('!Y-m-d', $to, $zone)->endOfDay());
    }

    /** Until the last day is over, more can be added. */
    public function isOver(): bool
    {
        return now()->gt($this->to);
    }

    /** The gifts given in these days. */
    public function gifts(): Builder
    {
        return CreditAllocation::where('employer_id', $this->employer->id)->whereBetween('allocated_at', $this->between());
    }

    /** The corrections recorded in these days, whenever the gift was given. */
    public function corrections(): Builder
    {
        return PayrollCorrection::where('employer_id', $this->employer->id)->whereBetween('created_at', $this->between());
    }

    /**
     * One row for each gift, then each correction, person by person. No total
     * rows: an import could count them twice. Read a few people at a time, all
     * from the same moment when the caller is in a transaction (PayrollFile).
     *
     * @return Generator<int, list<string>>
     */
    public function rows(): Generator
    {
        $theirs = fn (Builder $q) => $q->toBase()->select('employee_id');
        $corrected = CreditAllocation::where('employer_id', $this->employer->id)->whereIn('id', $this->corrections()->select('credit_allocation_id'));
        $people = Employee::where('employer_id', $this->employer->id)
            ->where(fn (Builder $q) => $q->whereIn('id', $theirs($this->gifts()))->orWhereIn('id', $theirs($corrected)));

        foreach ($people->lazyById(self::BATCH)->chunk(self::BATCH) as $batch) {
            $batch = $batch->collect()->keyBy('id');
            $gifts = $this->gifts()->whereIn('employee_id', $batch->keys())->orderBy('allocated_at')->orderBy('id')->get()->groupBy('employee_id');
            $corrections = $this->corrections()->with(['gift', 'cancels'])
                ->whereIn('credit_allocation_id', CreditAllocation::where('employer_id', $this->employer->id)->whereIn('employee_id', $batch->keys())->select('id'))
                ->orderBy('id')->get()->groupBy(fn (PayrollCorrection $c) => $c->gift->employee_id);
            foreach ($batch as $id => $person) {
                foreach ($gifts->get($id, []) as $gift) {
                    yield $this->giftRow($gift->setRelation('employee', $person));
                }
                foreach ($corrections->get($id, []) as $correction) {
                    $correction->gift->setRelation('employee', $person);
                    yield $this->correctionRow($correction);
                }
            }
        }
    }

    /** How many rows the file must have, less the headings. */
    public function countRows(): int
    {
        return $this->gifts()->count() + $this->corrections()->count();
    }

    /**
     * Totals for the page. The estimate counts only gifts with a choice.
     *
     * @return array{people: int, cents: int, by: array<string, int>, estimate: array{wages: int, employer_tax: int, extra: int, total: int, credits: int}}
     */
    public function summary(): array
    {
        $by = ['employee' => 0, 'employer' => 0, 'none' => 0];
        $estimate = ['credits' => 0, 'wages' => 0, 'employer_tax' => 0, 'extra' => 0, 'total' => 0];
        $known = [];   // most gifts share a few amounts, so each sum is worked out once
        $this->gifts()->chunkById(self::BATCH * 4, function (Collection $gifts) use (&$by, &$estimate, &$known) {
            foreach (GiftTax::of($gifts) as $gift) {
                $cover = $gift->cover();
                $cents = $gift->gift->amount_cents;
                $by[$cover === null ? 'none' : $cover->value] += $cents;
                if ($cover !== null) {
                    $day = $gift->givenOn();
                    $one = $known["{$day->year} {$cover->value} {$cents}"] ??= PayrollTax::forEmployer($this->employer, [$cents], $cover, $day);
                    foreach ($estimate as $key => $sum) {
                        $estimate[$key] = $sum + $one[$key];
                    }
                }
            }
        });

        return ['people' => $this->gifts()->distinct()->count('employee_id'), 'cents' => array_sum($by), 'by' => $by, 'estimate' => $estimate];
    }

    /** People given credits in these days who have no payroll number. */
    public function numbersMissing(): int
    {
        return Employee::where('employer_id', $this->employer->id)->whereNull('payroll_number')->whereIn('id', $this->gifts()->toBase()->select('employee_id'))->count();
    }

    /** @return array{Carbon, Carbon} */
    private function between(): array
    {
        return [$this->from->copy()->utc(), $this->to->copy()->utc()];
    }

    public static function coverText(?TaxCover $cover): string
    {
        return $cover?->short() ?? 'Not recorded';
    }

    /** What payroll does with a correction. The gift's own row never changes, so this says which instruction it replaces. */
    public static function whatToDo(PayrollCorrection $c): string
    {
        $number = 'G-'.$c->credit_allocation_id;

        return match ($c->kind) {
            PayrollCorrectionKind::CoverChanged => "This replaces the tax instruction on gift {$number}. ".self::changedTo($c->new_cover),
            PayrollCorrectionKind::GivenByMistake => 'The employee keeps these credits, so wages don\'t change because of this. Ask your accountant.',
            PayrollCorrectionKind::Repaid => (new GiftTax($c->gift, collect()))->sameYear($c)
                ? 'Repaid in the same year as the gift. Ask your payroll service to correct that year\'s wages and taxes.'
                : 'Repaid in a later year than the gift. The IRS allows a correction of Social Security and Medicare tax, but not of income tax withholding, and asks for a W-2c.',
            PayrollCorrectionKind::Cancelled => 'Cancels the correction recorded on '.$c->cancels->recordedOn()->format('Y-m-d').' ('.lcfirst($c->cancels->kind->label()).'). '
                .($c->cancels->kind === PayrollCorrectionKind::CoverChanged
                    ? "This replaces the tax instruction on gift {$number} again. ".self::changedTo($c->cancels->old_cover)
                    : 'If payroll already used it, undo it.'),
        };
    }

    /** The new instruction, and what to do if payroll already followed the one before. */
    private static function changedTo(?TaxCover $cover): string
    {
        return match ($cover) {
            TaxCover::Employer => 'The employer now covers the tax. '.self::GROSS_UP.' If the credits are already in taxable wages, don\'t add them a second time. '
                .'If payroll already took this tax from their pay, ask your payroll service how to give it back.',
            TaxCover::Employee => 'The tax now comes out of the employee\'s regular pay, with no extra pay. If the credits are already in taxable wages, don\'t add them a second time. '
                .'If payroll already added extra pay for this gift, ask your payroll service how to correct it.',
            null => 'No choice is recorded now. HR can choose on the Payroll & Tax page. If payroll already took tax or added extra pay for this gift, ask your payroll service what to do.',
        };
    }

    private static function taxText(?TaxCover $cover): string
    {
        return match ($cover) {
            TaxCover::Employee => self::FROM_PAY,
            TaxCover::Employer => self::GROSS_UP,
            null => 'Not recorded. HR can choose on the Payroll & Tax page.',
        };
    }

    /** @return list<string> */
    private function giftRow(CreditAllocation $gift): array
    {
        $day = $gift->allocated_at->copy()->setTimezone(config('fraud.timezone'))->format('Y-m-d');

        return ['Gift', (string) $gift->employee->payroll_number, $gift->employee->initials(), $gift->employee->publicNumber(), $day, 'G-'.$gift->id, $day,
            ($gift->occasion ?? Occasion::Monthly)->label(), Money::toDollars($gift->amount_cents), self::DONT_PAY_AGAIN,
            self::coverText($gift->tax_cover), self::taxText($gift->tax_cover), '', '', PayrollTax::NOTICE];
    }

    /** @return list<string> */
    private function correctionRow(PayrollCorrection $c): array
    {
        $gift = $c->gift;
        $cancelled = $c->kind === PayrollCorrectionKind::Cancelled ? $c->cancels : null;
        $cover = match (true) {
            $c->kind === PayrollCorrectionKind::CoverChanged => self::coverText($c->new_cover),
            $cancelled?->kind === PayrollCorrectionKind::CoverChanged => self::coverText($cancelled->old_cover),
            default => '',
        };
        $repaid = match (true) {
            $c->kind === PayrollCorrectionKind::Repaid => Money::toDollars($c->amount_cents),
            $cancelled?->kind === PayrollCorrectionKind::Repaid => '-'.Money::toDollars($cancelled->amount_cents),
            default => '',
        };

        return ['Correction', (string) $gift->employee->payroll_number, $gift->employee->initials(), $gift->employee->publicNumber(), $c->recordedOn()->format('Y-m-d'), 'G-'.$gift->id,
            $gift->allocated_at->copy()->setTimezone(config('fraud.timezone'))->format('Y-m-d'), ($gift->occasion ?? Occasion::Monthly)->label(), '',
            'No new credits in this row. Nothing to pay in cash for it.', $cover, self::whatToDo($c), self::detail($c), $repaid, PayrollTax::NOTICE];
    }

    /** "Who covers the tax changed: Employee to Employer (gross-up)" */
    public static function detail(PayrollCorrection $c): string
    {
        return $c->kind->label().match ($c->kind) {
            PayrollCorrectionKind::CoverChanged => ': '.self::coverText($c->old_cover).' to '.self::coverText($c->new_cover),
            PayrollCorrectionKind::Repaid => ' on '.$c->repaid_on->format('Y-m-d'),
            PayrollCorrectionKind::Cancelled => ': '.self::detail($c->cancels),
            PayrollCorrectionKind::GivenByMistake => '',
        };
    }
}
