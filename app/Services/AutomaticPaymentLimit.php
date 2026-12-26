<?php

namespace App\Services;

use App\Models\Redemption;
use App\Support\PaymentLimits;

/**
 * The money rule after Redemption Fraud Detection (ADR 0053): a payment over
 * the limits waits for a person, however safe the AI says it is. It can only
 * make things stricter: it never clears one the AI held. The AI is never
 * told about it.
 */
class AutomaticPaymentLimit
{
    /**
     * The columns saved on a new payment: the limits, the employee's 24-hour
     * total with this payment, and why it must wait (limit_reason, null when
     * the limits don't stop it).
     *
     * Call it inside the transaction that records the payment, after the
     * employee's row is locked and before any other plain read: then of two
     * payments at the same moment the second sees the first.
     *
     * @return array{limit_reason: ?string, limit_payment_cents: ?int, limit_daily_cents: ?int, limit_daily_total_cents: int}
     */
    public function check(int $employeeId, int $cents): array
    {
        $total = $this->clearedInLast24Hours($employeeId) + $cents;
        $limits = PaymentLimits::current();

        return [
            'limit_reason' => $limits === null ? PaymentLimits::NOT_SET : $limits->reasonToWait($cents, $total),
            'limit_payment_cents' => $limits?->paymentCents,
            'limit_daily_cents' => $limits?->dailyCents,
            'limit_daily_total_cents' => $total,
        ];
    }

    /**
     * Everything this employee paid without a person looking, at any shop and
     * either way of paying. A refund frees no room; a payment a person
     * decided doesn't count, nor does seeded history.
     */
    private function clearedInLast24Hours(int $employeeId): int
    {
        return (int) Redemption::where('employee_id', $employeeId)->clearedWithoutAPerson()
            ->where('created_at', '>', now()->subHours(24))->sum('amount_cents');
    }
}
