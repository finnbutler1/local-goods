<?php

namespace App\Support;

use App\Models\District;
use App\Models\Redemption;
use App\Models\RedemptionDecision;
use Carbon\CarbonInterface;

/**
 * How long a waiting payment usually takes in its district, and who decides
 * (ADR 0059): the median of real decisions there in the last 90 days.
 *
 * Left out: cancelled payments (nobody reviewed them), the seeded history and
 * rows backfilled later (their times are made up). It never says or depends
 * on why a payment waited, and never names a person.
 */
final class ReviewTimes
{
    public const DAYS = 90;

    /** Fewer real decisions than this say nothing useful about the next one. */
    public const ENOUGH = 10;

    public const NOT_ENOUGH = 'Not enough reviews yet.';

    public const LONGER = 'This is taking longer than usual.';

    /** @var array<string, ?int> district id => median minutes, for this request */
    private array $usual = [];

    /** @var array<string, string> */
    private array $deciders = [];

    /** The median in minutes, or null with too few decisions. */
    public function usualMinutes(?int $districtId): ?int
    {
        return $this->usual[(string) $districtId] ??= $this->median($districtId);
    }

    private function median(?int $districtId): ?int
    {
        if ($districtId === null) {
            return null;
        }
        $minutes = RedemptionDecision::query()
            ->whereIn('redemption_decisions.decision', [RedemptionDecision::APPROVE, RedemptionDecision::DENY])
            ->where('redemption_decisions.backfilled', false)
            ->where('redemption_decisions.decided_at', '>=', now()->subDays(self::DAYS))
            ->whereHas('redemption', fn ($q) => $q->inDistrict($districtId)->where(fn ($q) => $q->whereNull('scored_by')->orWhere('scored_by', '!=', 'seed')))
            ->with('redemption:id,created_at')->orderBy('id')->get()
            ->map(fn (RedemptionDecision $d) => max(0, $d->redemption->created_at->diffInMinutes($d->decided_at)));

        return $minutes->count() < self::ENOUGH ? null : (int) round($minutes->median());
    }

    /** "about 25 minutes", "about 3 hours", "about 2 days": rounded, so it doesn't promise more than it knows. */
    public static function words(int $minutes): string
    {
        [$n, $unit] = match (true) {
            $minutes < 5 => [5, 'under'],
            $minutes < 58 => [(int) round($minutes / 5) * 5, 'minute'],
            $minutes < 23.5 * 60 => [(int) round($minutes / 60), 'hour'],
            default => [(int) round($minutes / 1440), 'day'],
        };

        return $unit === 'under' ? 'under 5 minutes' : "about {$n} {$unit}".($n === 1 ? '' : 's');
    }

    public function usualLine(?int $districtId): string
    {
        $usual = $this->usualMinutes($districtId);

        return 'Usual review time: '.($usual === null ? lcfirst(self::NOT_ENOUGH) : self::words($usual).'.');
    }

    /** One line under a waiting payment: how long so far, the usual time, and whether it is past it. */
    public function line(Redemption $payment): string
    {
        $district = $payment->merchant->district_id;
        $usual = $this->usualMinutes($district);
        $waited = self::waited($payment->created_at);

        return "Waiting {$waited}. ".$this->usualLine($district)
            .($usual !== null && $payment->created_at->diffInMinutes(now()) > max($usual, 5) ? ' '.self::LONGER : '');
    }

    public static function waited(CarbonInterface $since): string
    {
        return $since->diffInSeconds(now()) < 60 ? 'less than a minute' : WaitingForAPerson::age($since);
    }

    /** "The BID or Local Goods", or "Local Goods" where the district has no BID partner. */
    public function decider(?int $districtId): string
    {
        return $this->deciders[(string) $districtId] ??= District::find($districtId)?->bid !== null ? 'the BID or Local Goods' : 'Local Goods';
    }
}
