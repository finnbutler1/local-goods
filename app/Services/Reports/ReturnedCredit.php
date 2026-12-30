<?php

namespace App\Services\Reports;

use App\Models\CreditLedgerEntry;
use App\Models\Employer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Credit that came back to an employer because a payment was not approved
 * (ADR 0016), as the employer may read it (ADR 0062). Shown the moment it came
 * back, its amount and day would be one person's payment. So it waits, like
 * every figure about spending (EmployerSpending): it shows with the first
 * update that covers it, and at the latest when its month opens on the 5th.
 * Until then nothing the employer reads or tries may include it: "ready to
 * give", the gift and refund checks, the report and Repeat Last Month all use
 * Employer::readyCents().
 *
 * The ledger is untouched: the credit is the employer's from the moment it
 * came back, and Local Goods' own pages and money checks count it at once.
 */
final class ReturnedCredit
{
    /** @var Collection<int, CreditLedgerEntry> the lines the employer may read of now */
    public readonly Collection $shown;

    /** Came back, and not shown yet. */
    public readonly int $heldBackCents;

    public function __construct(Employer $employer, ?Carbon $before = null, ?EmployerSpending $spending = null)
    {
        $lines = CreditLedgerEntry::where('employer_id', $employer->id)->where('type', CreditLedgerEntry::TYPE_REVIEW_DENIED_TO_EMPLOYER)
            ->when($before, fn ($q) => $q->where('created_at', '<', $before->copy()->utc()))->with('redemption.demoActivity')->orderBy('created_at')->orderBy('id')->get();
        // Most employers have none, and then nothing about spending is read.
        $spending ??= $lines->isEmpty() ? null : new EmployerSpending($employer);
        [$this->shown, $waiting] = $lines->partition(function (CreditLedgerEntry $line) use ($spending) {
            $month = $spending->month($line->created_at);

            return $spending->isOpen($line->created_at) || ($month['through'] !== null && $line->created_at->lt($month['through']));
        });
        $this->heldBackCents = (int) $waiting->sum('amount_cents');
    }

    /**
     * One row for each month, so no row says on which day a payment was refused.
     *
     * @return Collection<int, array{month: Carbon, cents: int, count: int, generated: bool}> newest first
     */
    public function byMonth(): Collection
    {
        return $this->shown->groupBy(fn (CreditLedgerEntry $line) => $line->created_at->copy()->setTimezone(config('fraud.timezone'))->format('Y-m'))
            ->map(fn (Collection $lines, string $month) => [
                'month' => Carbon::parse($month.'-01', config('fraud.timezone')), 'cents' => (int) $lines->sum('amount_cents'), 'count' => $lines->count(),
                'generated' => $lines->every(fn (CreditLedgerEntry $line) => (bool) $line->redemption?->isGeneratedDemoActivity()),
            ])->sortKeysDesc()->values();
    }
}
