<?php

namespace App\Services\Payroll;

use App\Enums\TaxCover;
use App\Models\CreditAllocation;
use App\Models\Employee;
use Illuminate\Support\Collection;

/**
 * What an employee reads about a gift and their pay (ADR 0065). Never an
 * amount or a date: payroll decides both. Each line says what the employer's
 * record says now, so it stays right when HR changes the choice. Never a
 * mistake or a repayment HR recorded, and nothing for a building's resident.
 */
final class PaycheckNote
{
    public const GENERAL = 'Credits from an employer usually count as pay, so they may show on your pay stub, and tax may come out of your regular pay. Your employer\'s payroll decides how. Ask them if you have a question.';

    public static function for(?TaxCover $cover): ?string
    {
        return match ($cover) {
            TaxCover::Employee => 'Payroll tax: your employer\'s record now says the tax comes out of your regular pay. Your employer can change this.',
            TaxCover::Employer => 'Payroll tax: your employer\'s record now says it plans to cover the tax. Your employer can change this.',
            null => null,   // not recorded: the general words only
        };
    }

    /**
     * @param  Collection<int, int>  $giftIds  only this employee's own gifts are read, whatever is asked
     * @return array<int, string> by gift id; only gifts with a choice
     */
    public static function byGift(Employee $employee, Collection $giftIds): array
    {
        if ($employee->employer->isBuilding()) {
            return [];
        }
        $notes = [];
        foreach ($giftIds->filter()->unique()->chunk(500) as $ids) {
            foreach (GiftTax::of(CreditAllocation::where('employee_id', $employee->id)->whereKey($ids->all())->get()) as $id => $gift) {
                $notes[$id] = self::for($gift->cover());
            }
        }

        return array_filter($notes);
    }
}
