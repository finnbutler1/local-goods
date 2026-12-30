<?php

namespace App\Services\Buildings;

use App\Enums\AuditAction;
use App\Enums\Occasion;
use App\Exceptions\EmployeeCantReceive;
use App\Exceptions\EmployeeOptedOut;
use App\Models\CreditAllocation;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\CreditLedger;
use App\Services\EmployerProgram;
use App\Services\MonthlyGifts;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Credits a residential building gives for a move-in, a renewal, a referral
 * or a month (ADR 0062). The manager picks an occasion and people, looks at
 * the list, and approves exactly that list or nothing. The amount is the
 * building's own for that occasion, the same for everyone, never typed.
 *
 * A move-in gift is once per person, ever. A monthly gift is once a month, as
 * in Repeat Last Month. A second renewal or referral gift in one month is
 * allowed, but only when the manager says so on purpose. CreditLedger does
 * the rest: opt-outs, people who left, the balance and the ledger lines.
 */
final class BuildingGifts
{
    public const READY = 'ready';

    /** Had this gift this month already: only with the extra tick. */
    public const AGAIN = 'again';

    public const HAD_MOVE_IN = 'had_move_in';

    public const HAD_MONTH = 'had_month';

    public const LEFT = 'left';

    public const OPTED_OUT = 'opted_out';

    public const NO_ACCESS = 'no_access';

    /** Who gets the gift when the list is approved. */
    public const GETS_IT = [self::READY, self::AGAIN];

    public const NOBODY = 'Choose at least one resident.';

    public const NOBODY_LEFT = 'Nobody on this list can get this gift, so nothing was given.';

    public const CHANGED = 'Something changed since you looked, so nothing was given. Look at the list again.';

    public const TICK_AGAIN = 'Someone on this list already got this gift this month. Nothing was given. Tick the box if you mean to give another.';

    public function __construct(private CreditLedger $ledger) {}

    /**
     * What approving would do now.
     *
     * @param  list<int>|null  $residentIds  null = everyone who can receive credits
     * @return array{occasion: Occasion, cents: int, rows: list<array{resident: Employee, status: string}>, people: int, total: int, again: int, ready_cents: int, seen: string}
     *
     * @throws InvalidArgumentException when the occasion is off here, or nobody was chosen
     */
    public function preview(Employer $building, Occasion $occasion, ?array $residentIds): array
    {
        $cents = in_array($occasion, $building->activeOccasions(), true) ? $building->occasionCents($occasion) : null;
        if ($cents === null || $cents <= 0) {
            throw new InvalidArgumentException('That occasion is off in this building. Set an amount for it first.');
        }

        $receiving = $building->employees()->receivingCredits()->pluck('id')->flip();
        $people = $building->employees()->whereKey($residentIds ?? $receiving->keys())->orderBy('id')->get();
        if ($people->isEmpty() || ($residentIds !== null && $people->count() !== count(array_unique($residentIds)))) {
            throw new InvalidArgumentException(self::NOBODY);
        }
        $had = $this->had($building, $occasion);

        $rows = $people->map(fn (Employee $person) => ['resident' => $person, 'status' => match (true) {
            $person->hasLeft() => self::LEFT,
            $person->hasOptedOutOfCredits() => self::OPTED_OUT,
            ! $receiving->has($person->id) => self::NO_ACCESS,
            ! isset($had[$person->id]) => self::READY,
            $occasion === Occasion::MoveIn => self::HAD_MOVE_IN,
            $occasion === Occasion::Monthly => self::HAD_MONTH,
            default => self::AGAIN,
        }])->all();
        $gets = count(array_filter($rows, fn (array $row) => in_array($row['status'], self::GETS_IT, true)));

        return [
            'occasion' => $occasion, 'cents' => $cents, 'rows' => $rows, 'people' => $gets, 'total' => $gets * $cents,
            'again' => count(array_filter($rows, fn (array $row) => $row['status'] === self::AGAIN)), 'ready_cents' => $building->readyCents(),
            'seen' => hash_hmac('sha256', json_encode(['building-gifts', $building->id, $occasion->value, $cents, MonthlyGifts::monthOf(now())->format('Y-m'),
                array_map(fn (array $row) => [$row['resident']->id, $row['status']], $rows)], JSON_THROW_ON_ERROR), (string) config('app.key')),
        ];
    }

    /**
     * Gives exactly the list the manager looked at, or nothing.
     *
     * @param  list<int>  $residentIds  everyone on the list, also those it leaves out
     * @param  string  $seen  the preview's fingerprint
     * @param  bool  $again  the manager ticked that a second gift this month is meant
     * @param  ?Closure(list<CreditAllocation>): void  $whenGiven  runs last, inside the transaction (FormAttempt::finish)
     * @return list<CreditAllocation>
     *
     * @throws InvalidArgumentException with the plain reason; nothing was given
     */
    public function approve(Employer $building, Occasion $occasion, array $residentIds, string $seen, bool $again, User $by, ?Closure $whenGiven = null): array
    {
        try {
            return DB::transaction(function () use ($building, $occasion, $residentIds, $seen, $again, $by, $whenGiven) {
                // The building first, as every gift does, so two approvals wait for each other. Locks before any plain read (ADR 0048).
                $locked = Employer::whereKey($building->id)->lockForUpdate()->firstOrFail();
                Employee::where('employer_id', $locked->id)->orderBy('id')->lockForUpdate()->get(['id']);

                $list = $this->preview($locked, $occasion, $residentIds);
                if (! hash_equals($list['seen'], $seen)) {
                    throw new InvalidArgumentException(self::CHANGED);
                }
                if ($list['people'] === 0) {
                    throw new InvalidArgumentException(self::NOBODY_LEFT);
                }
                if ($list['again'] > 0 && ! $again) {
                    throw new InvalidArgumentException(self::TICK_AGAIN);
                }

                $chosen = collect($list['rows'])->whereIn('status', self::GETS_IT)->pluck('resident');
                $gifts = $this->ledger->allocateMany($locked, $chosen, $list['cents'], $occasion);
                AuditLog::record(AuditAction::CreditsGiven, $by, $locked, ['employees' => count($gifts), 'each_cents' => $list['cents'], 'total_cents' => $list['total'], 'occasion' => $occasion->value]);
                $whenGiven && $whenGiven($gifts);

                return $gifts;
            });
        } catch (EmployeeOptedOut|EmployeeCantReceive) {
            throw new InvalidArgumentException(self::CHANGED);
        }
    }

    /**
     * Who had this gift already: ever for a move-in, this month (DC time) for the rest.
     *
     * @return array<int, int> resident id => any number
     */
    private function had(Employer $building, Occasion $occasion): array
    {
        [$start, $end] = EmployerProgram::month(now());

        return CreditAllocation::where('employer_id', $building->id)->where('occasion', $occasion->value)
            ->when($occasion !== Occasion::MoveIn, fn ($q) => $q->where('allocated_at', '>=', $start)->where('allocated_at', '<', $end))
            ->pluck('employee_id')->flip()->all();
    }
}
