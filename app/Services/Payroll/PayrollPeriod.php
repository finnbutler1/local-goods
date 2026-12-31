<?php

namespace App\Services\Payroll;

use App\Enums\Occasion;
use App\Enums\PayrollCorrectionKind;
use App\Enums\TaxCover;
use App\Models\CreditAllocation;
use App\Models\Employer;
use App\Models\PayrollCorrection;
use App\Support\Money;
use App\Support\PayrollTax;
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

    public const GROSS_UP = 'Gross-up: payroll adds only the extra amount that covers the tax.';

    /** @var Collection<int, GiftTax> given in these days, by gift id */
    public readonly Collection $gifts;

    /** @var Collection<int, PayrollCorrection> recorded in these days, oldest first */
    public readonly Collection $corrections;

    /** @var Collection<int, GiftTax> the gifts those corrections are about */
    private Collection $corrected;

    public function __construct(public readonly Employer $employer, public readonly Carbon $from, public readonly Carbon $to)
    {
        if ($employer->isBuilding()) {
            throw new LogicException('A building has no payroll file.');
        }
        $between = [$from->copy()->utc(), $to->copy()->utc()];
        $this->gifts = GiftTax::of(CreditAllocation::with('employee')->where('employer_id', $employer->id)
            ->whereBetween('allocated_at', $between)->orderBy('employee_id')->orderBy('allocated_at')->orderBy('id')->get());
        $this->corrections = PayrollCorrection::with(['gift.employee', 'cancels'])->where('employer_id', $employer->id)
            ->whereBetween('created_at', $between)->orderBy('id')->get();
        $this->corrected = GiftTax::of($this->corrections->pluck('gift')->unique('id')->values());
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

    /**
     * One row for each gift, then each correction, person by person. No total rows: an import could count them twice.
     *
     * @return list<list<string>>
     */
    public function rows(): array
    {
        $rows = [];
        foreach ($this->gifts as $gift) {
            $rows[] = [$gift->gift->employee_id, 0, $gift->gift->id, $this->giftRow($gift)];
        }
        foreach ($this->corrections as $correction) {
            $rows[] = [$correction->gift->employee_id, 1, $correction->id, $this->correctionRow($correction)];
        }
        usort($rows, fn (array $a, array $b) => array_slice($a, 0, 2) <=> array_slice($b, 0, 2));   // stable: gifts stay oldest first

        return array_column($rows, 3);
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
        foreach ($this->gifts as $gift) {
            $cover = $gift->cover();
            $by[$cover === null ? 'none' : $cover->value] += $gift->gift->amount_cents;
            if ($cover !== null) {
                $one = PayrollTax::forEmployer($this->employer, [$gift->gift->amount_cents], $cover, $gift->givenOn());
                foreach ($estimate as $key => $sum) {
                    $estimate[$key] = $sum + $one[$key];
                }
            }
        }

        return ['people' => $this->gifts->unique(fn (GiftTax $g) => $g->gift->employee_id)->count(), 'cents' => array_sum($by), 'by' => $by, 'estimate' => $estimate];
    }

    public static function coverText(?TaxCover $cover): string
    {
        return $cover?->short() ?? 'Not recorded';
    }

    /** What payroll does with a correction, in one or two sentences. */
    public function whatToDo(PayrollCorrection $c): string
    {
        $gift = $this->corrected->get($c->credit_allocation_id) ?? GiftTax::for($c->gift);

        return match ($c->kind) {
            PayrollCorrectionKind::CoverChanged => self::taxText($c->new_cover, true),
            PayrollCorrectionKind::GivenByMistake => 'The employee keeps these credits, so wages don\'t change because of this. Ask your accountant.',
            PayrollCorrectionKind::Repaid => $gift->sameYear($c)
                ? 'Repaid in the same year as the gift. Ask your payroll service to correct that year\'s wages and taxes.'
                : 'Repaid in a later year than the gift. The IRS allows a correction of Social Security and Medicare tax, but not of income tax withholding, and asks for a W-2c.',
            PayrollCorrectionKind::Cancelled => 'Cancels the correction recorded on '.$c->cancels->recordedOn()->format('Y-m-d').' ('.lcfirst($c->cancels->kind->label()).'). If payroll already used it, undo it.'
                .($c->cancels->kind === PayrollCorrectionKind::CoverChanged ? ' '.self::taxText($c->cancels->old_cover, true) : ''),
        };
    }

    private static function taxText(?TaxCover $cover, bool $changed = false): string
    {
        return match ($cover) {
            TaxCover::Employee => $changed ? 'Now take the tax from the employee\'s regular pay. Don\'t add an extra amount.' : 'Take the tax from the employee\'s regular pay.',
            TaxCover::Employer => $changed ? 'Now '.lcfirst(self::GROSS_UP) : self::GROSS_UP,
            null => 'Not recorded. HR can choose on the Payroll & Tax page.',
        };
    }

    /** @return list<string> */
    private function giftRow(GiftTax $tax): array
    {
        $gift = $tax->gift;
        $day = $tax->givenOn()->format('Y-m-d');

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
            'No new credits in this row. Nothing to pay in cash for it.', $cover, $this->whatToDo($c), self::detail($c), $repaid, PayrollTax::NOTICE];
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
