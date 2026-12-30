<?php

namespace App\Services\Reports;

use App\Models\CreditLedgerEntry as E;
use App\Models\MerchantPayout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How much of a finished month's spending the shops had been paid when the
 * month opened, on the 5th of the next one (ADR 0062). Fixed there: followed
 * live, it would jump by one person's payment each time a shop is paid.
 *
 * Shown only when the paid part and the unpaid part are each a safe group
 * (at least 5 people, nobody over half) or empty, because the reader also
 * has their sum. Reads the ledger only. A payout made for one sale pays that
 * sale; one for everything a shop was owed pays its oldest sales first.
 */
final class PaidToShops
{
    /** @param  Collection  $rows  the month's payments and refunds, as EmployerSpending shows them */
    public static function ofMonth(Collection $rows, Carbon $month): ?int
    {
        $paidSales = $rows->pluck('merchant_id')->unique()->flatMap(fn (int $shop) => self::paidSales($shop, EmployerSpending::opensOn($month)))->flip();
        [$paid, $unpaid] = $rows->partition(fn ($row) => $paidSales->has($row->redemption_id));
        $safe = fn (Collection $part) => $part->isEmpty() || SmallGroups::safePart($part);

        return $safe($paid) && $safe($unpaid) ? (int) $paid->sum('cents') : null;
    }

    /** @return list<int> the sales a shop had been paid for, in full, before $at */
    private static function paidSales(int $shop, Carbon $at): array
    {
        $lines = DB::table('credit_ledger_entries')->where('merchant_id', $shop)->where('created_at', '<', $at->copy()->utc())
            ->orderBy('created_at')->orderBy('id')->get(['type', 'amount_cents', 'redemption_id', 'merchant_payout_id']);

        // What each payout paid, less what came back: to one sale, or to whatever was oldest.
        [$payouts, $sales] = $lines->partition(fn ($line) => $line->merchant_payout_id !== null);
        $toSale = [];
        $toOldest = 0;
        $found = MerchantPayout::whereKey($payouts->pluck('merchant_payout_id')->unique())->get()->keyBy('id');
        foreach ($payouts->groupBy('merchant_payout_id') as $id => $moved) {
            $cents = -(int) $moved->sum('amount_cents');
            $payout = $found[$id];
            $sale = $payout->redemption_id ?? ($payout->status === MerchantPayout::STATUS_SIMULATED ? null : $payout->sale()?->id);
            $sale === null ? $toOldest += $cents : $toSale[$sale] = ($toSale[$sale] ?? 0) + $cents;
        }

        $paid = [];
        $inOrder = $sales->whereNotNull('redemption_id')->groupBy('redemption_id')
            ->sortBy(fn (Collection $of) => $of->search(fn ($line) => $line->type === E::TYPE_MERCHANT_EARNED));
        foreach ($inOrder as $sale => $of) {
            $owed = (int) $of->sum('amount_cents') - ($toSale[$sale] ?? 0);
            if ($owed <= 0) {
                $paid[] = (int) $sale;
            } elseif ($toOldest >= $owed) {
                $toOldest -= $owed;
                $paid[] = (int) $sale;
            } else {
                $toOldest = 0;   // the oldest sale not covered stops the rest, as a shop's bill would
            }
        }

        return $paid;
    }
}
