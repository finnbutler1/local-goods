<?php

namespace App\Services\Reports;

use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\Payments\OpenShortfalls;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Do the figures on the reports add up (ADR 0060)? Both sums of Measures for
 * every employer, every shop and everything together, and the figures next to
 * the records they come from. Read-only, never Stripe. Used by reports:check
 * and by the tests.
 */
final class AddingUp
{
    public const BOUGHT = 'Credits bought';

    public const SPENT = 'Spent';

    /** @return list<string> one sentence for each sum that fails: which, whose, and by how much; empty when all is well */
    public static function problems(): array
    {
        // One view of the data, so a sale made while this runs can't look like a difference.
        return DB::transaction(function () {
            $out = [];
            $all = Measures::district();
            array_push($out, ...self::sum('Everything', self::BOUGHT, Measures::BOUGHT_SUM, $all->credits()), ...self::sum('Everything', self::SPENT, Measures::SPENT_SUM, $all->payouts()));

            foreach (Employer::orderBy('id')->pluck('id') as $id) {
                $credits = Measures::employer($id)->credits();
                $people = DB::table('employees')->where('employer_id', $id)->select('id');
                array_push($out, ...self::sum('Employer #'.$id, self::BOUGHT, Measures::BOUGHT_SUM, $credits),
                    ...self::same('Employer #'.$id, Measures::BOUGHT, $credits, (int) CreditPurchase::where('employer_id', $id)->whereIn('status', CreditPurchase::PAID_STATUSES)->sum('amount_cents'), 'its paid purchases'),
                    ...self::same('Employer #'.$id, Measures::WAITING, $credits, (int) Redemption::whereIn('employee_id', $people)->where('status', Redemption::STATUS_UNDER_REVIEW)->sum('amount_cents'), 'its payments under review'),
                    ...self::same('Employer #'.$id, Measures::SPENT, $credits, (int) Redemption::whereIn('employee_id', clone $people)->where('status', Redemption::STATUS_APPROVED)->sum('amount_cents') - Measures::employer($id)->refundedByShopsCents(), 'its approved payments less refunds'),
                    ...self::same('Employer #'.$id, Measures::SHORT_OPEN, $credits, OpenShortfalls::forEmployer($id), 'its open shortfalls'));
            }
            foreach (Merchant::orderBy('id')->pluck('id') as $id) {
                array_push($out, ...self::sum('Shop #'.$id, self::SPENT, Measures::SPENT_SUM, Measures::shop($id)->payouts()));
            }

            return $out;
        });
    }

    /** @param array{0: list<string>, 1: list<string>} $sides @param array<string, int> $figures @return list<string> */
    public static function sum(string $whose, string $name, array $sides, array $figures): array
    {
        [$left, $right] = array_map(fn (array $side) => array_sum(array_map(fn ($f) => $figures[$f], $side)), $sides);
        if ($left === $right) {
            return [];
        }
        $words = fn (array $side) => implode(' + ', array_map(Measures::label(...), $side));

        return [$whose.': the "'.$name.'" sum is off by '.Money::format(abs($left - $right)).'. '.$words($sides[0]).' = '.Money::format($left).', but '.$words($sides[1]).' = '.Money::format($right).'.'];
    }

    /** @param array<string, int> $figures @return list<string> */
    private static function same(string $whose, string $figure, array $figures, int $record, string $from): array
    {
        return $figures[$figure] === $record ? [] : [$whose.': "'.Measures::label($figure).'" is '.Money::format($figures[$figure]).' in the ledger but '.Money::format($record).' from '.$from
            .', off by '.Money::format(abs($figures[$figure] - $record)).'.'];
    }
}
