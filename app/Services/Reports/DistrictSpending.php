<?php

namespace App\Services\Reports;

use App\Enums\Role;
use App\Models\District;
use App\Models\OrganizationMembership;
use App\Services\Sandbox\Sandbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Which payments the BID's report may count (ADR 0060). The report could
 * reach an employer, who knows its own part of every total.
 *
 * A month in which fewer than 3 employers' people spent follows the
 * employer's rules: it adds up what each employer's own report may show then
 * (EmployerSpending) and nothing else. So taking one employer's part away
 * leaves only what the other's own report shows. With 3 or more it is live,
 * once at least 5 people spent. Employers that share someone who runs them
 * count as one (ADR 0062): that person can take away both parts. Both date a payment and a late refund in the
 * same month as the employer's report.
 */
final class DistrictSpending
{
    /** With this many employers, one can't tell another's part by taking its own away. */
    public const ENOUGH_EMPLOYERS = 3;

    public readonly bool $instant;

    private readonly Carbon $now;

    /** @var Collection<int, EmployerSpending> by employer id, those whose people ever spent */
    private Collection $employers;

    /** Every payment and shop refund there is, for the first sale of a shop. */
    public readonly Collection $all;

    /** @var array<string, array{parts: list<Collection>, rows: Collection, few: bool, updated: ?Carbon}> */
    private array $months = [];

    public function __construct(District $district, ?Carbon $now = null)
    {
        $this->now = ($now ?? now())->copy()->setTimezone(config('fraud.timezone'));
        $this->instant = Sandbox::active();
        $this->all = Measures::district($district)->spending(null, $this->now->copy()->addSecond());
        $this->employers = $this->all->groupBy('employer_id')->map(fn (Collection $rows, int $id) => new EmployerSpending($id, $this->now, $rows->values()));
    }

    public function now(): Carbon
    {
        return $this->now->copy();
    }

    /**
     * What may be counted of the month containing $at.
     *
     * parts: the payments, in the groups a split must be safe in.
     * few: fewer than 3 separately run employers' people spent, so the employer's rules apply.
     * updated: the day the newest part changed last; null when complete, live or nothing shows.
     *
     * @return array{parts: list<Collection>, rows: Collection, few: bool, updated: ?Carbon}
     */
    public function month(Carbon $at): array
    {
        $start = $at->copy()->setTimezone(config('fraud.timezone'))->startOfMonth();

        return $this->months[$start->format('Y-m')] ??= $this->work($start);
    }

    /** @return array{parts: list<Collection>, rows: Collection, few: bool, updated: ?Carbon} */
    private function work(Carbon $start): array
    {
        $paid = $this->employers->map(fn (EmployerSpending $own) => $own->everything($start));
        $few = $this->runSeparately($paid->filter(fn (Collection $rows) => $rows->contains('refund', false))->keys(), $start) < self::ENOUGH_EMPLOYERS;
        if (! $few) {
            $rows = $paid->flatten(1);
            $rows = SmallGroups::enough($rows) ? $rows : collect();

            return ['parts' => $rows->isEmpty() ? [] : [$rows], 'rows' => $rows, 'few' => false, 'updated' => null];
        }
        $own = $this->employers->map(fn (EmployerSpending $own) => $own->month($start))->filter(fn (array $m) => $m['rows']->isNotEmpty());

        return ['parts' => $own->pluck('rows')->values()->all(), 'rows' => $own->pluck('rows')->flatten(1), 'few' => true, 'updated' => $own->pluck('updated')->filter()->max()];
    }

    /**
     * How many of these employers nobody can add up as one: two that share an
     * HR admin or building manager count once, and so do three in a chain.
     * Someone whose access ended counts until the month they lost it, since
     * they saw their part of it.
     *
     * @param  Collection<int, int>  $employers  ids
     */
    private function runSeparately(Collection $employers, Carbon $month): int
    {
        $together = $employers->mapWithKeys(fn (int $id) => [$id => $id])->all();
        $runBy = OrganizationMembership::where('organization_type', OrganizationMembership::TYPE_EMPLOYER)->where('role', Role::EmployerAdmin->value)
            ->whereIn('organization_id', $employers)->where(fn ($q) => $q->whereNull('revoked_at')->orWhere('revoked_at', '>=', $month->copy()->utc()))
            ->get(['user_id', 'organization_id'])->groupBy('user_id');
        foreach ($runBy as $own) {
            $same = $own->map(fn (OrganizationMembership $m) => $together[$m->organization_id])->unique()->all();
            $first = min($same);
            $together = array_map(fn (int $group) => in_array($group, $same, true) ? $first : $group, $together);
        }

        return count(array_unique($together));
    }
}
