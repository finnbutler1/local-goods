<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Mail\LeftEmployerEmail;
use App\Models\Employee;
use App\Models\EmployeeLeavingChange;
use App\Models\Employer;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Auth\SignInEmail;
use App\Services\Auth\SignInEmailChanges;
use App\Services\Email\Outbox;
use App\Services\Invitations\Invitations;
use App\Services\Payroll\PayrollNumbers;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

use function Illuminate\Support\defer;

/**
 * "They've left" and "They're back" (ADR 0061): the only writer of
 * employees.left_at.
 *
 * Leaving stops new gifts and nothing else: the wallet, its credits, the
 * sign-in and the history stay the person's. From then on their old employer
 * controls the work mailbox, so no link that opens the account goes there
 * (SignInEmail), links already sent stop working, and open invites for them
 * are revoked. "They're back" starts gifts again and reopens nothing else.
 * A resident who moves out keeps getting links at an address they confirmed:
 * it is their own (SignInEmail::movedOut, ADR 0062).
 *
 * Locks the employer, then the employee, as CreditLedger::allocate does, so a
 * gift and a leaving at the same moment never cross.
 */
class EmployeeLeaving
{
    public const NOT_YOURSELF = "You can't mark yourself as left. Another HR admin can.";

    public function __construct(private Invitations $invitations, private SignInEmail $signIn, private Outbox $outbox, private PayrollNumbers $numbers) {}

    /** Returns false when the person was already marked as left (nothing changed). */
    public function left(Employee $employee, User $by): bool
    {
        if ($employee->user_id !== null && $employee->user_id === $by->id) {
            throw new InvalidArgumentException($employee->employer?->isBuilding() ? 'You can\'t mark yourself as moved out. Another building manager can.' : self::NOT_YOURSELF);
        }

        return $this->change($employee, $by, true);
    }

    /** Returns false when the person wasn't marked as left (nothing changed). */
    public function back(Employee $employee, User $by): bool
    {
        return $this->change($employee, $by, false);
    }

    private function change(Employee $employee, User $by, bool $left): bool
    {
        $changed = DB::transaction(function () use ($employee, $by, $left) {
            $employer = Employer::whereKey($employee->employer_id)->lockForUpdate()->firstOrFail();
            $row = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            if ($row->hasLeft() === $left) {
                return false;
            }
            $row->forceFill(['left_at' => $left ? now() : null, 'invite_email' => null])->save();
            EmployeeLeavingChange::create(['employee_id' => $row->id, 'left' => $left, 'changed_by_user_id' => $by->id]);

            if ($left) {
                $this->invitations->revokeAllFor($row, $by);
                if ($row->user_id !== null) {
                    $login = User::findOrFail($row->user_id);
                    $employer->isBuilding() ? $this->signIn->movedOut($login) : $this->signIn->stopTrusting($login);
                }
            }
            if (! $left && $row->user_id !== null) {
                SignInEmailChanges::endForReturn(User::findOrFail($row->user_id));
            }
            if (! $left) {
                $this->numbers->giveUpIfTaken($row, $by);
            }
            AuditLog::record(AuditAction::EmployeeLeavingChanged, $by, $row, ['left' => $left]);

            return true;
        });
        $employee->refresh();

        if ($changed && $left && $employee->user_id !== null) {
            // After the page is sent: HR can't tell from the wait whether there was a second address.
            defer(fn () => $this->tell($employee));
        }

        return $changed;
    }

    /** What stays theirs, and how to keep it. To the work address and any personal one, with no link at all. */
    private function tell(Employee $employee): void
    {
        $user = User::find($employee->user_id);
        foreach ($user === null ? [] : array_unique(array_filter([$user->email, SignInEmail::personal($user)])) as $address) {
            rescue(fn () => $this->outbox->send(new LeftEmployerEmail((string) $employee->employer?->name, (bool) $employee->employer?->isBuilding(), SignInEmail::forLinks($user) !== null), $address, $user));
        }
    }
}
