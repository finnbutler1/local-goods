<?php

namespace App\Services\Payroll;

use App\Enums\PayrollCorrectionKind;
use App\Enums\TaxCover;
use App\Models\CreditAllocation;
use App\Models\PayrollCorrection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * One gift with everything HR recorded about it for payroll (ADR 0065),
 * worked out from the rows each time. Only reads, and never what anyone spent
 * or has left.
 */
final readonly class GiftTax
{
    /** @param  Collection<int, PayrollCorrection>  $corrections  this gift's, oldest first */
    public function __construct(public CreditAllocation $gift, public Collection $corrections) {}

    /**
     * @param  Collection<int, CreditAllocation>  $gifts  one employer's
     * @return Collection<int, self> by gift id
     */
    public static function of(Collection $gifts): Collection
    {
        $rows = collect();
        foreach ($gifts->groupBy('employer_id') as $employerId => $theirs) {
            foreach ($theirs->pluck('id')->chunk(500) as $ids) {
                $rows = $rows->concat(PayrollCorrection::where('employer_id', $employerId)->whereIn('credit_allocation_id', $ids)->orderBy('id')->get());
            }
        }
        $rows = $rows->groupBy('credit_allocation_id');

        return $gifts->mapWithKeys(fn (CreditAllocation $gift) => [$gift->id => new self($gift, $rows->get($gift->id, collect()))]);
    }

    public static function for(CreditAllocation $gift): self
    {
        return self::of(collect([$gift]))->first();
    }

    /** The day it was given, in DC. Its year is the year of the wages. */
    public function givenOn(): Carbon
    {
        return $this->gift->allocated_at->copy()->setTimezone(config('fraud.timezone'));
    }

    /** @return Collection<int, PayrollCorrection> what still counts: neither cancelled nor a cancellation */
    public function active(): Collection
    {
        $cancelled = $this->corrections->pluck('cancels_id')->filter()->flip();

        return $this->corrections->reject(fn (PayrollCorrection $c) => $c->kind === PayrollCorrectionKind::Cancelled || $cancelled->has($c->id))->values();
    }

    /** Who covers the tax now; null = not recorded. */
    public function cover(): ?TaxCover
    {
        $last = $this->active()->where('kind', PayrollCorrectionKind::CoverChanged)->last();

        return $last === null ? $this->gift->tax_cover : $last->new_cover;
    }

    public function isMistake(): bool
    {
        return $this->active()->contains('kind', PayrollCorrectionKind::GivenByMistake);
    }

    public function repaidCents(): int
    {
        return (int) $this->active()->where('kind', PayrollCorrectionKind::Repaid)->sum('amount_cents');
    }

    public function repaidSameYearCents(): int
    {
        return (int) $this->active()->where('kind', PayrollCorrectionKind::Repaid)->filter($this->sameYear(...))->sum('amount_cents');
    }

    public function leftToRepayCents(): int
    {
        return max(0, $this->gift->amount_cents - $this->repaidCents());
    }

    /** Changes of the choice are cancelled newest first: each one starts from the one before it. */
    public function mayCancel(PayrollCorrection $correction): bool
    {
        $active = $this->active();

        return $active->contains('id', $correction->id) && ($correction->kind !== PayrollCorrectionKind::CoverChanged
            || $active->where('kind', PayrollCorrectionKind::CoverChanged)->last()->id === $correction->id);
    }

    /** Repaid in the calendar year of the gift (DC time)? For an earlier year, payroll can correct less. */
    public function sameYear(PayrollCorrection $repaid): bool
    {
        return (int) $repaid->repaid_on->format('Y') === $this->givenOn()->year;
    }
}
