<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\Merchant;
use App\Models\Redemption;
use Illuminate\Support\Collection;

/**
 * The shops one employee or resident may spend at now (ADR 0066): their own
 * district's, taking sales, of the same world (Merchant::redeemableFor). In
 * one order everywhere, and ORDER says which. "Pay again" and "New to you"
 * come from the person's own payments, for their own pages only; nothing
 * about looking at a shop is kept, so nothing here can use it.
 */
final class PlacesToSpend
{
    /** Said wherever the whole list is shown. Keep it true of MerchantGroups::ordered(). */
    public const ORDER = 'Kinds of shop take turns, then A to Z. No shop can pay to be higher.';

    /** Shops in "Pay again". */
    public const PAY_AGAIN = 3;

    /** Shops in "New to you". */
    public const NEW_TO_YOU = 3;

    private const PAID = [Redemption::STATUS_APPROVED, Redemption::STATUS_UNDER_REVIEW];

    /** @param  Collection<int, Merchant>  $all */
    private function __construct(private Employee $employee, public readonly Collection $all) {}

    public static function of(Employee $employee): self
    {
        return new self($employee, MerchantGroups::ordered(Merchant::redeemableFor($employee)->orderBy('name')->get()));
    }

    public function find(?int $id): ?Merchant
    {
        return $this->all->firstWhere('id', $id);
    }

    /** @return Collection<string, string> the kinds there are, in order */
    public function groups(): Collection
    {
        return collect(MerchantGroups::GROUPS)->filter(fn ($label, $key) => $this->all->contains(fn (Merchant $m) => MerchantGroups::groupOf((string) $m->category) === $key));
    }

    /** The last few shops they paid and can still pay, newest first (ADR 0059). @return Collection<int, Merchant> */
    public function payAgain(): Collection
    {
        return $this->employee->redemptions()->whereIn('status', self::PAID)->latest()->latest('id')->take(50)->pluck('merchant_id')->unique()
            ->map(fn (int $id) => $this->find($id))->filter()->take(self::PAY_AGAIN)->values();
    }

    /** Shops they have never paid, in the list's own order. None when that is every shop: the list says it already. @return Collection<int, Merchant> */
    public function newToYou(): Collection
    {
        $paid = $this->employee->redemptions()->whereIn('status', self::PAID)->distinct()->pluck('merchant_id')->all();
        $new = $this->all->reject(fn (Merchant $m) => in_array($m->id, $paid, true))->values();

        return $new->count() === $this->all->count() ? $new->take(0) : $new->take(self::NEW_TO_YOU);
    }
}
