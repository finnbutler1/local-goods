<?php

namespace Tests\Concerns;

use App\Models\PaymentLimitChange;

/**
 * Sets the automatic payment limits (ADR 0053) for a test, as a new row. A
 * test about something else that clears large payments calls highPaymentLimits()
 * itself, so it is plain to see that the $50 and $75 rule isn't on in it.
 */
trait SetsPaymentLimits
{
    protected function setPaymentLimits(int $paymentCents, int $dailyCents): PaymentLimitChange
    {
        return PaymentLimitChange::create(['payment_cents' => $paymentCents, 'daily_cents' => $dailyCents, 'reason' => 'Test limits']);
    }

    /** The highest that can be set: $500 each. */
    protected function highPaymentLimits(): PaymentLimitChange
    {
        return $this->setPaymentLimits(50000, 50000);
    }
}
