<?php

namespace App\Support;

use App\Models\PaymentLimitChange;

/**
 * The automatic payment limits (ADR 0053): the most one payment, and one
 * employee's payments in any 24 hours, may come to and still clear without a
 * person. Totals include tax. Exactly at a limit can still clear.
 *
 * The newest payment_limit_changes row is the setting. None, or one that
 * makes no sense, is null here, and then every payment waits for a person.
 */
final class PaymentLimits
{
    /** $500: the most either limit can be set to, so a slip of the keyboard can't switch the rule off. */
    public const MAX_CENTS = 50000;

    /** One payment is over the limit by itself. */
    public const OVER_PAYMENT = 'over_payment';

    /** With what cleared without a person in the 24 hours before, it is over the total. */
    public const OVER_DAILY = 'over_daily';

    /** There is no valid limit to check against. */
    public const NOT_SET = 'not_set';

    public function __construct(public readonly int $paymentCents, public readonly int $dailyCents, public readonly int $changeId = 0) {}

    public static function current(): ?self
    {
        $change = PaymentLimitChange::orderByDesc('id')->first();
        if ($change === null) {
            return null;
        }
        $limits = new self((int) $change->payment_cents, (int) $change->daily_cents, $change->id);

        return $limits->isValid() ? $limits : null;
    }

    /** $0 is a real setting: every payment waits. */
    public function isValid(): bool
    {
        return $this->paymentCents >= 0 && $this->paymentCents <= $this->dailyCents && $this->dailyCents <= self::MAX_CENTS;
    }

    /** Why a payment must wait for a person, or null when the limits don't stop it. $dailyTotalCents includes the payment. */
    public function reasonToWait(int $cents, int $dailyTotalCents): ?string
    {
        return match (true) {
            ! $this->isValid() => self::NOT_SET,
            $cents > $this->paymentCents => self::OVER_PAYMENT,
            $dailyTotalCents > $this->dailyCents => self::OVER_DAILY,
            default => null,
        };
    }

    public function isRaisedBy(self $new): bool
    {
        return $new->paymentCents > $this->paymentCents || $new->dailyCents > $this->dailyCents;
    }

    public function label(): string
    {
        return Money::format($this->paymentCents).' for one payment, '.Money::format($this->dailyCents).' in 24 hours';
    }
}
