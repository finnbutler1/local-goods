<?php

namespace App\Services\Payroll;

use App\Enums\AuditAction;
use App\Enums\PayrollCorrectionKind;
use App\Enums\TaxCover;
use App\Models\CreditAllocation;
use App\Models\Employer;
use App\Models\PayrollCorrection;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Money;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only writer of payroll_corrections (ADR 0065). Every row is dated the
 * moment it is recorded, so a payroll file already handed over never changes.
 * Nothing here moves credits, touches the ledger or edits an earlier row.
 *
 * Locks the employer first, then the gift, and only then reads what is there:
 * two corrections saved at once are taken one after the other, so repayments
 * can never add up to more than the gift.
 */
class PayrollCorrections
{
    public const SAME = 'That is already the choice for this gift. Nothing was recorded.';

    public const ALREADY_A_MISTAKE = 'This gift is already marked as given by mistake. Nothing was recorded.';

    public const BAD_DAY = 'Enter the day it was repaid: not before the gift, and not after today.';

    public const NOTHING_LEFT = 'All of this gift is already recorded as repaid. Nothing was recorded.';

    public const CANT_CANCEL = 'That correction was already cancelled, or a newer change has to be cancelled first. Nothing was changed.';

    public const NOT_FOUND = 'That gift isn\'t yours to correct.';

    /** @param  ?Closure(PayrollCorrection): void  $whenSaved  runs last, inside the transaction (FormAttempt::finish) */
    public function changeCover(Employer $employer, CreditAllocation $gift, TaxCover $to, User $by, ?Closure $whenSaved = null): PayrollCorrection
    {
        return $this->record($employer, $gift, $by, $whenSaved, function (GiftTax $now) use ($to) {
            if ($now->cover() === $to) {
                throw new InvalidArgumentException(self::SAME);
            }

            return ['kind' => PayrollCorrectionKind::CoverChanged, 'old_cover' => $now->cover(), 'new_cover' => $to];
        });
    }

    /** @param  ?Closure(PayrollCorrection): void  $whenSaved */
    public function givenByMistake(Employer $employer, CreditAllocation $gift, User $by, ?Closure $whenSaved = null): PayrollCorrection
    {
        return $this->record($employer, $gift, $by, $whenSaved, function (GiftTax $now) {
            if ($now->isMistake()) {
                throw new InvalidArgumentException(self::ALREADY_A_MISTAKE);
            }
            // One more than the marks already there, all of them cancelled. The database refuses the same one twice.
            $time = $now->corrections->where('kind', PayrollCorrectionKind::GivenByMistake)->count() + 1;

            return ['kind' => PayrollCorrectionKind::GivenByMistake, 'once_ref' => "mistake:{$now->gift->id}:{$time}"];
        });
    }

    /**
     * @param  string  $day  Y-m-d, a calendar day in DC
     * @param  ?Closure(PayrollCorrection): void  $whenSaved
     */
    public function repaid(Employer $employer, CreditAllocation $gift, int $cents, string $day, User $by, ?Closure $whenSaved = null): PayrollCorrection
    {
        return $this->record($employer, $gift, $by, $whenSaved, function (GiftTax $now) use ($cents, $day) {
            $today = now()->setTimezone(config('fraud.timezone'))->format('Y-m-d');
            if (! Carbon::canBeCreatedFromFormat($day, 'Y-m-d') || $day < $now->givenOn()->format('Y-m-d') || $day > $today) {
                throw new InvalidArgumentException(self::BAD_DAY);
            }
            $left = $now->leftToRepayCents();
            if ($left === 0) {
                throw new InvalidArgumentException(self::NOTHING_LEFT);
            }
            if ($cents < 1 || $cents > $left) {
                throw new InvalidArgumentException(self::tooMuch($left));
            }

            return ['kind' => PayrollCorrectionKind::Repaid, 'amount_cents' => $cents, 'repaid_on' => $day];
        });
    }

    public static function tooMuch(int $left): string
    {
        return 'Enter an amount up to '.Money::format($left).', which is what is left of this gift. Nothing was recorded.';
    }

    /** A new row that takes back an earlier one, dated now. Once, and never a cancellation. */
    public function cancel(Employer $employer, PayrollCorrection $correction, User $by): PayrollCorrection
    {
        return $this->record($employer, $correction->gift, $by, null, function (GiftTax $now) use ($correction) {
            if (! $now->mayCancel($correction)) {
                throw new InvalidArgumentException(self::CANT_CANCEL);
            }

            return ['kind' => PayrollCorrectionKind::Cancelled, 'cancels_id' => $correction->id];
        });
    }

    /** @param  Closure(GiftTax): array<string, mixed>  $decide  reads the gift as it is now, under the locks */
    private function record(Employer $employer, CreditAllocation $gift, User $by, ?Closure $whenSaved, Closure $decide): PayrollCorrection
    {
        return DB::transaction(function () use ($employer, $gift, $by, $whenSaved, $decide) {
            $locked = Employer::whereKey($employer->id)->lockForUpdate()->firstOrFail();
            $row = CreditAllocation::whereKey($gift->id)->where('employer_id', $locked->id)->lockForUpdate()->first();
            if ($row === null || $locked->isBuilding()) {
                throw new InvalidArgumentException(self::NOT_FOUND);
            }
            $before = PayrollCorrection::where('employer_id', $locked->id)->where('credit_allocation_id', $row->id)->orderBy('id')->lockForUpdate()->get();
            $what = $decide(new GiftTax($row, $before));

            $saved = PayrollCorrection::create($what + ['employer_id' => $locked->id, 'credit_allocation_id' => $row->id, 'recorded_by_user_id' => $by->id]);
            AuditLog::record(AuditAction::PayrollCorrected, $by, $saved, ['kind' => $saved->kind->value, 'amount_cents' => $saved->amount_cents]);
            $whenSaved && $whenSaved($saved);

            return $saved;
        });
    }
}
