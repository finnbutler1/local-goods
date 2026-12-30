<?php

namespace App\Support;

use App\Enums\OrganizationKind;
use App\Models\Redemption;

/**
 * The one place that says how a payment stands (ADR 0059), to its employee and
 * its shop: what happened, whether anything was charged, and what happens
 * next. Every screen, pop-up and message uses these words, so they can't
 * disagree.
 *
 * Always read from the saved payment, so "Approved" and "Hand over the order"
 * are never said early. It never says why a payment waited: not that the AI
 * held it, not that it was over a limit, and nothing that differs between the
 * two. Only the people who decide see that, on Fraud Review.
 */
final class PaymentStatus
{
    public const APPROVED = 'approved';

    public const WAITING = 'waiting';

    /** Not approved; the credits are back with the employee. */
    public const NOT_APPROVED = 'not_approved';

    /** Not approved; the credits went back to the employer. */
    public const NOT_APPROVED_EMPLOYER = 'not_approved_employer';

    public const CANCELLED = 'cancelled';

    /** At the counter: what the shop does when a payment has to wait. */
    public const AT_THE_COUNTER = 'Ask them to pay another way and press Cancel this payment, or hold the order until it\'s approved.';

    public const CHECKING_SHOP = 'Checking. Don\'t hand over the order yet.';

    private function __construct(private Redemption $payment, public readonly string $key) {}

    /** Load merchant, employee and decision first on lists. */
    public static function of(Redemption $payment): self
    {
        return new self($payment, match (true) {
            $payment->isApproved() => self::APPROVED,
            $payment->isUnderReview() => self::WAITING,
            $payment->isCancelled() => self::CANCELLED,
            $payment->decision?->credit_returned_to === 'employer' => self::NOT_APPROVED_EMPLOYER,
            default => self::NOT_APPROVED,
        });
    }

    public function heading(): string
    {
        return match ($this->key) {
            self::APPROVED => 'Approved',
            self::WAITING => 'Waiting for a person',
            self::CANCELLED => 'Cancelled',
            default => 'Not approved',
        };
    }

    /** "employer", or "building" for a resident. */
    private function giver(): string
    {
        return ($this->payment->employee?->employer?->organizationKind() ?? OrganizationKind::Employer)->giver();
    }

    /** To the employee: was anything charged? */
    public function employeeCharged(): string
    {
        $amount = $this->amount();
        $shop = $this->payment->merchant->name;

        return match ($this->key) {
            self::APPROVED => "You used {$amount} of your credits at {$shop}.",
            self::WAITING => "{$amount} of your credits is set aside, and {$shop} hasn't been paid.",
            self::NOT_APPROVED => "The shop wasn't paid. {$amount} is back in your credits.",
            self::NOT_APPROVED_EMPLOYER => "The shop wasn't paid. {$amount} went back to your {$this->giver()}.",
            self::CANCELLED => "The shop wasn't paid. {$amount} is back in your credits.",
        };
    }

    /** To the employee: what happens next? */
    public function employeeNext(): string
    {
        $shop = $this->payment->merchant->name;

        return match ($this->key) {
            self::APPROVED => $this->payment->isInPerson()
                ? "{$shop} confirmed it at the counter and sees it on their Local Goods dashboard."
                : "Show this screen at the counter. The clock is live, so it can't be a saved screenshot. {$shop} also sees this payment on their Local Goods dashboard.",
            self::WAITING => $this->whoDecides().' Some payments wait like this, and it doesn\'t mean anything is wrong. If it isn\'t approved, the credits go back to you or your '.$this->giver().'.'
                .($this->payment->isInPerson() ? ' If you pay another way, ask the shop to cancel this payment and your credits come back.' : ''),
            self::NOT_APPROVED => 'You can spend them again.',
            self::NOT_APPROVED_EMPLOYER => 'Questions? Contact Local Goods.',
            self::CANCELLED => 'You can spend them again.',
        };
    }

    /** To the shop: is it owed this? */
    public function shopCharged(): string
    {
        return match ($this->key) {
            self::APPROVED => 'You\'re owed it on Local Goods.',
            self::WAITING => 'You aren\'t owed this yet. '.$this->whoDecides(),
            self::CANCELLED => 'You aren\'t owed this. The credits went back to the customer.',
            default => 'You aren\'t owed this.',
        };
    }

    /** To the shop: what now? Empty when there is nothing to do. */
    public function shopNext(): string
    {
        return match ($this->key) {
            self::APPROVED => 'Hand over the order.',
            self::WAITING => $this->payment->isInPerson() ? self::AT_THE_COUNTER : 'Hold the order until it\'s approved.',
            default => '',
        };
    }

    /** Under a waiting payment: how long so far and how long it usually takes. Null once decided. */
    public function reviewTime(): ?string
    {
        return $this->isWaiting() ? app(ReviewTimes::class)->line($this->payment) : null;
    }

    /** To the employee once a waiting payment is decided: which one, and what happened to the credits. */
    public function decidedForEmployee(): string
    {
        return "{$this->payment->merchant->name}, {$this->amount()}: {$this->heading()}. {$this->employeeCharged()}";
    }

    /** The same to the shop: initials only. */
    public function decidedForShop(): string
    {
        return "{$this->amount()} from {$this->payment->employee->initials()}: {$this->heading()}. {$this->shopCharged()}"
            .($this->isApproved() ? ' If you held the order, you can hand it over now.' : '');
    }

    /** One line in the wallet's lists under a payment that didn't go through, or null. */
    public function creditsLine(): ?string
    {
        return match ($this->key) {
            self::NOT_APPROVED, self::CANCELLED => 'Credits back in your balance',
            self::NOT_APPROVED_EMPLOYER => 'Credits went back to your '.$this->giver(),
            default => null,
        };
    }

    public function isApproved(): bool
    {
        return $this->key === self::APPROVED;
    }

    public function isWaiting(): bool
    {
        return $this->key === self::WAITING;
    }

    /** Never a name; "Local Goods" alone where the district has no BID partner. */
    private function whoDecides(): string
    {
        return 'A person at '.app(ReviewTimes::class)->decider($this->payment->merchant->district_id).' will decide.';
    }

    private function amount(): string
    {
        return Money::format($this->payment->amount_cents);
    }
}
