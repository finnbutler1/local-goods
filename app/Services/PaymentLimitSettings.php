<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Models\PaymentLimitChange;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Money;
use App\Support\PasswordAgain;
use App\Support\PaymentLimits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LogicException;

/**
 * The only place the automatic payment limits change (ADR 0053). Platform
 * admin only, always with a reason, and only against the limits they
 * reviewed. Raising either limit also needs their password again; lowering
 * doesn't, so tightening is never slowed down. Each change is a new audit
 * row, and applies to new payments only.
 */
class PaymentLimitSettings
{
    public const WRONG_PASSWORD = PasswordAgain::WRONG;

    public function change(User $by, PaymentLimits $new, string $reason, int $reviewedChangeId, ?string $password = null): PaymentLimitChange
    {
        if (! Gate::forUser($by)->allows('change-payment-limits')) {
            throw new LogicException('Only the platform admin changes the payment limits.');
        }
        if (! $new->isValid()) {
            throw new InvalidArgumentException(self::rule());
        }
        if (($reason = trim($reason)) === '') {
            throw new InvalidArgumentException('Write a reason for the change.');
        }

        // Before the transaction, so a wrong try still counts after it rolls back.
        $passwordProblem = PasswordAgain::problem($by, $password);

        return DB::transaction(function () use ($by, $new, $reason, $reviewedChangeId, $passwordProblem) {
            // One change at a time: everyone queues on the first row, before anything is read.
            PaymentLimitChange::orderBy('id')->lockForUpdate()->first();
            $newest = PaymentLimitChange::orderByDesc('id')->first();
            $current = PaymentLimits::current();

            if ($current !== null && $current->paymentCents === $new->paymentCents && $current->dailyCents === $new->dailyCents) {
                throw new InvalidArgumentException('Those are already the limits, so nothing was saved.');
            }
            if (($newest->id ?? 0) !== $reviewedChangeId) {
                throw new InvalidArgumentException('The limits were changed since you reviewed this, so nothing was saved. Review the change again.');
            }
            if (self::needsPassword($current, $new) && $passwordProblem !== null) {
                throw new PaymentLimitPasswordNeeded($passwordProblem);
            }

            $change = PaymentLimitChange::create([
                'payment_cents' => $new->paymentCents, 'daily_cents' => $new->dailyCents,
                'previous_payment_cents' => $newest?->payment_cents, 'previous_daily_cents' => $newest?->daily_cents,
                'reason' => $reason, 'changed_by_user_id' => $by->id,
            ]);
            AuditLog::record(AuditAction::PaymentLimitsChanged, $by, $change, $change->only('payment_cents', 'daily_cents', 'previous_payment_cents', 'previous_daily_cents'));

            return $change;
        });
    }

    /** Raising either one. With no valid limit every payment waits, so setting one is a raise too. */
    public static function needsPassword(?PaymentLimits $current, PaymentLimits $new): bool
    {
        return $current === null || $current->isRaisedBy($new);
    }

    public static function rule(): string
    {
        return 'Each limit is from $0 to '.Money::format(PaymentLimits::MAX_CENTS).', and the 24-hour total is at least the limit for one payment.';
    }
}
