<?php

namespace App\Services;

use App\Models\CreditLedgerEntry;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\Redemption;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The BID impact page's numbers, read from the ledger only (ADR 0017). Each
 * dollar is a merchant_earned entry: the one entry CreditLedger writes when a
 * redemption clears, never while it is held. Entries are dated by when the
 * redemption happened (not when it cleared) in Washington, DC time, the same
 * as EmployerMetrics, so the BID and HR dashboards always agree. Employees
 * are only ever counted, never named.
 *
 * Dollars are net of completed refunds (ADR 0028): each merchant_refunded
 * ledger line comes off in the week and month the refund completed
 * (CompletedRefunds), so the totals, the weekly trend, the employer rows and
 * the recirculation estimate's input all agree. Visits and counts of people
 * and places are unchanged by a refund.
 *
 * With a district (ADR 0047 step 2), everything counts only spending at
 * merchants in that district and only its employers, employees and
 * merchants: what that district's BID admin sees. Without one, every
 * district (the public landing page's totals).
 */
class BidImpactMetrics
{
    public function __construct(private EmployerMetrics $employerMetrics) {}

    /**
     * @return array{
     *     month: Carbon, has_activity: bool,
     *     this_month: array{spent_cents: int, visits: int, merchants: int, employees: int, employers: int},
     *     all_time: array{spent_cents: int, visits: int, merchants: int, employees: int, employers: int},
     *     refunded: array{this_month: int, all_time: int},
     *     enrolled: int, employers_total: int, merchants_total: int, held_count: int, held_cents: int,
     *     weeks: list<array{start: Carbon, visits: int, cents: int, refunded_cents: int}>,
     *     employers: list<array{employer: Employer, metrics: array<string, mixed>}>,
     *     recirculation_cents: ?int
     * }
     */
    public function for(?Carbon $now = null, ?District $district = null): array
    {
        $now = ($now ?? now())->copy()->setTimezone(config('fraud.timezone'));
        [$monthStart] = EmployerProgram::month($now);
        $trendStart = $now->copy()->startOfWeek(Carbon::MONDAY)->subWeeks(EmployerMetrics::TREND_WEEKS - 1);
        $from = $monthStart->copy()->min($trendStart->copy()->utc());

        $recent = $this->earned($district)
            ->select([
                'credit_ledger_entries.amount_cents', 'credit_ledger_entries.merchant_id',
                'redemptions.employee_id', 'employees.employer_id', 'redemptions.created_at as happened_at',
            ])
            ->where('redemptions.created_at', '>=', $from)
            ->where('redemptions.created_at', '<=', $now->copy()->utc())
            ->toBase()->get()
            ->each(fn ($row) => $row->happened_at = Carbon::parse($row->happened_at, 'UTC'));
        $thisMonth = $recent->filter(fn ($row) => $row->happened_at->gte($monthStart))->values();
        $refunds = CompletedRefunds::rows($from, $now, districtId: $district?->id);
        $monthRefunded = (int) $refunds->filter(fn ($row) => $row->at->gte($monthStart))->sum('cents');
        $month = $this->summarise($thisMonth);
        $month['spent_cents'] -= $monthRefunded;

        $held = Redemption::query()->when($district, fn ($q) => $q->inDistrict($district))
            ->where('status', Redemption::STATUS_UNDER_REVIEW)->where('created_at', '>=', $monthStart)->get(['amount_cents']);
        $allTime = $this->totals($district);
        $employers = fn () => Employer::query()->when($district, fn ($q) => $q->inDistrict($district));

        return [
            'month' => $now->copy()->startOfMonth(),
            'has_activity' => $allTime['visits'] > 0,
            'this_month' => $month,
            'all_time' => $allTime,
            'refunded' => ['this_month' => $monthRefunded, 'all_time' => self::refundedCents($district)],
            'enrolled' => Employee::query()->when($district, fn ($q) => $q->whereIn('employer_id', $employers()->select('id')))->count(),
            'employers_total' => $employers()->count(),
            'merchants_total' => Merchant::query()->when($district, fn ($q) => $q->inDistrict($district))->count(),
            'held_count' => $held->count(),
            'held_cents' => (int) $held->sum('amount_cents'),
            'weeks' => $this->weeks($recent, $trendStart, $refunds),
            'employers' => $employers()->orderBy('id')->get()
                ->map(fn (Employer $employer) => ['employer' => $employer, 'metrics' => $this->employerMetrics->for($employer, $now)])
                ->all(),
            'recirculation_cents' => $allTime['spent_cents'] > 0 ? self::recirculationCents($allTime['spent_cents']) : null,
        ];
    }

    /**
     * Since launch, straight from the ledger: what the landing page shows
     * (every demo district: $demoWorldOnly, so a real organization's figures
     * never appear under the landing page's "Demo data" label, ADR 0047
     * step 8), or one district's.
     *
     * @return array{spent_cents: int, visits: int, merchants: int, employees: int, employers: int}
     */
    public function totals(?District $district = null, bool $demoWorldOnly = false): array
    {
        $row = $this->earned($district, $demoWorldOnly)->toBase()->selectRaw(
            'COALESCE(SUM(credit_ledger_entries.amount_cents), 0) AS spent_cents, COUNT(*) AS visits, '
            .'COUNT(DISTINCT credit_ledger_entries.merchant_id) AS merchants, COUNT(DISTINCT redemptions.employee_id) AS employees, '
            .'COUNT(DISTINCT employees.employer_id) AS employers'
        )->first();

        return [
            'spent_cents' => (int) $row->spent_cents - self::refundedCents($district, $demoWorldOnly),
            'visits' => (int) $row->visits,
            'merchants' => (int) $row->merchants,
            'employees' => (int) $row->employees,
            'employers' => (int) $row->employers,
        ];
    }

    /** Every completed refund since launch (ADR 0028), as a positive number; at merchants in $district only, if given. */
    public static function refundedCents(?District $district = null, bool $demoWorldOnly = false): int
    {
        return -(int) CreditLedgerEntry::where('type', CreditLedgerEntry::TYPE_MERCHANT_REFUNDED)
            ->when($district, fn ($q) => $q->whereIn('merchant_id', Merchant::inDistrict($district)->select('id')))
            ->when($demoWorldOnly, fn ($q) => $q->whereIn('merchant_id', Merchant::where('is_demo', true)->select('id')))
            ->sum('amount_cents');
    }

    /** "If the national study's rate held here": an outside study's rate, never measured by Local Goods. */
    public static function recirculationCents(int $spentCents): int
    {
        return (int) round($spentCents * config('impact.recirculation.independent_rate'));
    }

    /** Every merchant_earned ledger entry (at merchants in $district, if given), joined to its redemption and that employee for the employer and date. */
    private function earned(?District $district = null, bool $demoWorldOnly = false): Builder
    {
        return CreditLedgerEntry::query()
            ->where('credit_ledger_entries.type', CreditLedgerEntry::TYPE_MERCHANT_EARNED)
            ->when($district, fn ($q) => $q->whereIn('credit_ledger_entries.merchant_id', Merchant::inDistrict($district)->select('id')))
            ->when($demoWorldOnly, fn ($q) => $q->whereIn('credit_ledger_entries.merchant_id', Merchant::where('is_demo', true)->select('id')))
            ->join('redemptions', 'redemptions.id', '=', 'credit_ledger_entries.redemption_id')
            ->join('employees', 'employees.id', '=', 'redemptions.employee_id');
    }

    /** @return array{spent_cents: int, visits: int, merchants: int, employees: int, employers: int} */
    private function summarise(Collection $rows): array
    {
        return [
            'spent_cents' => (int) $rows->sum('amount_cents'),
            'visits' => $rows->count(),
            'merchants' => $rows->pluck('merchant_id')->unique()->count(),
            'employees' => $rows->pluck('employee_id')->unique()->count(),
            'employers' => $rows->pluck('employer_id')->unique()->count(),
        ];
    }

    /**
     * Monday-to-Sunday weeks, oldest first; the last is this week so far.
     * cents is net of refunds completed that week.
     *
     * @return list<array{start: Carbon, visits: int, cents: int, refunded_cents: int}>
     */
    private function weeks(Collection $rows, Carbon $trendStart, Collection $refunds): array
    {
        $tz = config('fraud.timezone');
        $byWeek = $rows->groupBy(fn ($row) => $row->happened_at->copy()->setTimezone($tz)->startOfWeek(Carbon::MONDAY)->toDateString());
        $refundedByWeek = $refunds->groupBy(fn ($row) => CompletedRefunds::weekOf($row));

        return collect(range(0, EmployerMetrics::TREND_WEEKS - 1))->map(function (int $i) use ($trendStart, $byWeek, $refundedByWeek) {
            $start = $trendStart->copy()->addWeeks($i);
            $week = $byWeek->get($start->toDateString(), collect());
            $refunded = (int) $refundedByWeek->get($start->toDateString(), collect())->sum('cents');

            return ['start' => $start, 'visits' => $week->count(), 'cents' => (int) $week->sum('amount_cents') - $refunded, 'refunded_cents' => $refunded];
        })->all();
    }
}
