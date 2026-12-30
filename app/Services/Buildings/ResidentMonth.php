<?php

namespace App\Services\Buildings;

use App\Models\Employee;
use App\Services\Reports\Measures;
use Illuminate\Support\Carbon;

/**
 * What a resident sees about themselves in their own wallet (ADR 0062): what
 * they spent this calendar month, and how many different shops they have
 * tried, ever. A payment counts the day it clears, less refunds. Only the
 * wallet reads it, for the person signed in: no manager, shop or BID does
 * (ResidentWalletTest).
 */
final class ResidentMonth
{
    private function __construct(public readonly string $month, public readonly int $spentCents, public readonly int $shopsThisMonth, public readonly int $shopsEver) {}

    public static function of(Employee $resident): self
    {
        $start = Carbon::now(config('fraud.timezone'))->startOfMonth();
        $rows = Measures::ownSpending($resident)->spending();
        $month = $rows->filter(fn ($row) => $row->at->gte($start));
        $shops = fn ($rows) => $rows->where('refund', false)->pluck('merchant_id')->unique()->count();

        return new self($start->format('F'), (int) $month->sum('cents'), $shops($month), $shops($rows));
    }
}
