<?php

namespace App\Support;

use App\Models\Correction;
use App\Models\District;
use App\Models\Merchant;
use App\Models\MerchantChangeRequest;
use App\Models\Redemption;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * What is waiting for a person to decide (ADR 0032): payments Redemption
 * Fraud Detection held, refund requests, and shops' new names and addresses,
 * that nobody has decided yet. Shown
 * on the admin homes, the corrections queue and the demo activity page, so
 * the queue never looks neglected. Nothing is ever decided automatically:
 * past overdue_days an item is shown plainly as overdue, not hidden.
 * With a district, only that district's (ADR 0047 step 2): what its BID
 * admin sees. Without one, every district (platform admin, console).
 *
 * payments(), refunds() and changes() are the only queries for what is undecided: the
 * counts, Fraud Review's list, the list on Shops, the reminders and the daily summary all start
 * from them, so they can't disagree (WaitingPaymentsListTest).
 */
final class WaitingForAPerson
{
    /** Every payment nobody has decided yet, however old. */
    public static function payments(District|int|null $district = null): Builder
    {
        return Redemption::query()->when($district, fn ($q) => $q->inDistrict($district))->where('status', Redemption::STATUS_UNDER_REVIEW);
    }

    /** Every refund request nobody has decided yet. */
    public static function refunds(District|int|null $district = null): Builder
    {
        return Correction::query()->when($district, fn ($q) => $q->inDistrict($district))->where('status', Correction::STATUS_REQUESTED);
    }

    /** Every live shop's new name or address nobody has decided yet (ADR 0058). */
    public static function changes(District|int|null $district = null): Builder
    {
        return MerchantChangeRequest::query()->when($district, fn ($q) => $q->whereIn('merchant_id', Merchant::inDistrict($district)->select('id')))
            ->where('status', MerchantChangeRequest::REQUESTED);
    }

    /**
     * @return array{held: int, held_oldest: ?CarbonInterface, refunds: int, refunds_oldest: ?CarbonInterface, changes: int, changes_oldest: ?CarbonInterface, overdue_days: int, overdue: bool, total: int}
     */
    public static function summary(?District $district = null): array
    {
        $held = self::payments($district);
        $refunds = self::refunds($district);
        $heldOldest = (clone $held)->min('created_at');
        $refundsOldest = (clone $refunds)->min('created_at');
        $changes = self::changes($district);
        $changesOldest = (clone $changes)->min('created_at');
        $days = (int) config('demo_activity.queue.overdue_days', 3);
        $cutoff = now()->subDays($days);

        $summary = [
            'held' => $held->count(),
            'held_oldest' => $heldOldest ? Carbon::parse($heldOldest) : null,
            'refunds' => $refunds->count(),
            'refunds_oldest' => $refundsOldest ? Carbon::parse($refundsOldest) : null,
            'changes' => $changes->count(),
            'changes_oldest' => $changesOldest ? Carbon::parse($changesOldest) : null,
            'overdue_days' => $days,
        ];

        return $summary + [
            'overdue' => collect(['held_oldest', 'refunds_oldest', 'changes_oldest'])->contains(fn ($oldest) => $summary[$oldest]?->lt($cutoff) ?? false),
            'total' => $summary['held'] + $summary['refunds'] + $summary['changes'],
        ];
    }

    /** "3 days", "5 hours", "12 minutes": how long the oldest has waited. */
    public static function age(CarbonInterface $since): string
    {
        return $since->diffForHumans(now(), ['syntax' => CarbonInterface::DIFF_ABSOLUTE, 'parts' => 1]);
    }
}
