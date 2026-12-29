<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One line in the immutable credit ledger. Corrections are made by adding
 * a new entry, never by editing or deleting an old one.
 *
 * Every entry belongs to exactly one account: an employee (their wallet),
 * the employer (credits bought but not yet handed out), a merchant
 * (cleared redemptions not yet paid out) or the Local Goods platform (fees
 * it earned, ADR 0021). A balance is always the sum of an account's
 * entries. See docs/adr/0012.
 */
class CreditLedgerEntry extends Model
{
    public const TYPE_ALLOWANCE = 'allowance';

    public const TYPE_REDEMPTION = 'redemption';

    /** A person approved a held redemption: the reserved credits are spent (amount 0, already debited). */
    public const TYPE_REVIEW_APPROVED = 'review_approved';

    /** A person denied a held redemption as "no purchase happened": the reserved credits go back to the employee. */
    public const TYPE_REVIEW_REJECTED = 'review_rejected';

    /** Employer account: a person denied a held redemption as suspected abuse, so its credits go back to the employer's pool (ADR 0016). */
    public const TYPE_REVIEW_DENIED_TO_EMPLOYER = 'review_denied_to_employer';

    /** Employer account: the employer bought credits. */
    public const TYPE_PURCHASE = 'purchase';

    /** Employer account: credits handed to an employee (the employee side is an allowance entry). */
    public const TYPE_ALLOCATION_OUT = 'allocation_out';

    /** Merchant account: a redemption was cleared, so the merchant is owed it. Never written while held. */
    public const TYPE_MERCHANT_EARNED = 'merchant_earned';

    /** Merchant account: money paid out to the merchant. */
    public const TYPE_PAYOUT = 'payout';

    /**
     * Merchant account: a transfer was reversed in the Stripe Dashboard, so the merchant is owed exactly what came back,
     * one line per reversal, linked to its Stripe movement (ADR 0051). A line with no movement was written before ADR 0051
     * and is always the whole transfer.
     */
    public const TYPE_PAYOUT_REVERSED = 'payout_reversed';

    /** Platform account: the platform fee paid on top of a purchase's credits (ADR 0021). Never on the employer's balance. */
    public const TYPE_PLATFORM_FEE = 'platform_fee';

    /** The employer platform fee per participating employee (ADR 0042), on the platform account. Paid with a purchase, never credits. */
    public const TYPE_EMPLOYER_PLATFORM_FEE = 'employer_platform_fee';

    /** Fees paid on top of a credit purchase, each on the platform account: the percent fee (ADR 0021) and the per-employee fee (ADR 0042). */
    public const PURCHASE_FEE_TYPES = [self::TYPE_PLATFORM_FEE, self::TYPE_EMPLOYER_PLATFORM_FEE];

    /** Merchant account: the Local Goods merchant fee on a cleared redemption (ADR 0029), taken from what the merchant is owed. */
    public const TYPE_MERCHANT_FEE = 'merchant_fee';

    /** Platform account: the same merchant fee, kept by Local Goods (ADR 0029). With TYPE_MERCHANT_FEE it adds up to zero. */
    public const TYPE_PLATFORM_MERCHANT_FEE = 'platform_merchant_fee';

    /** Merchant account: a refund's share of the merchant fee, given back to the merchant (ADR 0029). */
    public const TYPE_MERCHANT_FEE_RETURNED = 'merchant_fee_returned';

    /** Platform account: the same share, given back by Local Goods (ADR 0029). With TYPE_MERCHANT_FEE_RETURNED it adds up to zero. */
    public const TYPE_PLATFORM_MERCHANT_FEE_RETURNED = 'platform_merchant_fee_returned';

    /** Employee account: a cleared redemption was refunded (all or part), so the credits come back (ADR 0028). */
    public const TYPE_REFUND = 'refund';

    /** Merchant account: the earning for a refunded part of a redemption is taken back (ADR 0028). */
    public const TYPE_MERCHANT_REFUNDED = 'merchant_refunded';

    /** Merchant account: for a refund, that part of its Stripe transfer was reversed and came back (ADR 0028). Not a TYPE_PAYOUT_REVERSED: nothing is owed again. */
    public const TYPE_REFUND_REVERSAL = 'refund_reversal';

    /** Employer account: unspent credits held while their refund to the card goes through (ADR 0028), like a held redemption. */
    public const TYPE_EMPLOYER_REFUND_HOLD = 'employer_refund_hold';

    /** Employer account: Stripe (or the simulation) confirmed a refund of held credits. Amount 0: the hold already took them. */
    public const TYPE_EMPLOYER_REFUNDED = 'employer_refunded';

    /** Employer account, amount 0: Stripe said that refund failed after it had succeeded, so its money is back and its credits are held again (ADR 0051). */
    public const TYPE_EMPLOYER_REFUND_RETURNED = 'employer_refund_returned';

    /** Employer account: a refund that won't happen (closed after a failure); the held credits come back. */
    public const TYPE_EMPLOYER_REFUND_RELEASED = 'employer_refund_released';

    /** Platform account: earned fees swept out of the customer funds account to Local Goods Operating (ADR 0034). Negative. */
    public const TYPE_OPERATING_SWEEP = 'operating_sweep';

    /** Platform account: Stripe definitely refused a sweep, so its amount is back with the unswept fees (ADR 0034). With TYPE_OPERATING_SWEEP it adds up to zero. */
    public const TYPE_OPERATING_SWEEP_RETURNED = 'operating_sweep_returned';

    /** Platform account: a sent sweep (or part of it) was reversed in the Stripe Dashboard, so that much is back with the unswept fees (ADR 0051). One line per reversal. */
    public const TYPE_OPERATING_SWEEP_REVERSED = 'operating_sweep_reversed';

    /**
     * Platform account: a district paid its BID annual program fee in Stripe test mode (ADR 0044).
     * Local Goods revenue, never customer funds. Not a purchase fee: it has no credit purchase.
     */
    public const TYPE_BID_PROGRAM_FEE = 'bid_program_fee';

    /** "platform" is true on platform-account entries and null on every other one. */
    public const ACCOUNT_COLUMNS = ['employee_id', 'employer_id', 'merchant_id', 'platform'];

    public const UPDATED_AT = null;

    /**
     * Stripe moved the money of a card payment without the app: a refund made in its Dashboard (ADR 0051). Each line is for one
     * movement; the amount is what could be taken, so it can be less than Stripe moved (the rest is an open shortfall), even 0.
     */
    public const TYPE_STRIPE_CREDITS_TAKEN = 'stripe_credits_taken';

    /** Employer account: that money came back, so its credits do too. */
    public const TYPE_STRIPE_CREDITS_RETURNED = 'stripe_credits_returned';

    /** Platform account: the refunded part that was a fee Local Goods had earned (ADR 0051). */
    public const TYPE_STRIPE_FEES_TAKEN = 'stripe_fees_taken';

    /** Platform account: that money came back, so the fee does too. */
    public const TYPE_STRIPE_FEES_RETURNED = 'stripe_fees_returned';

    /** Employer account: a platform admin collected a shortfall from its unspent credits (ADR 0051). */
    public const TYPE_SHORTFALL_COLLECTED = 'shortfall_collected';

    /** Platform account: a platform admin covered a shortfall from fees earned through Stripe and not yet swept (ADR 0051). */
    public const TYPE_SHORTFALL_COVERED = 'shortfall_covered';

    /** Platform account: the money came back after all, so Local Goods gets back what it covered. */
    public const TYPE_SHORTFALL_COVER_REPAID = 'shortfall_cover_repaid';

    /** Those of the types above on the platform account, all of it money earned through Stripe. */
    public const STRIPE_PLATFORM_TYPES = [self::TYPE_STRIPE_FEES_TAKEN, self::TYPE_STRIPE_FEES_RETURNED, self::TYPE_SHORTFALL_COVERED, self::TYPE_SHORTFALL_COVER_REPAID];

    /** Every line for card money Stripe moved without the app, and for settling what could not be taken. */
    public const STRIPE_PAYMENT_TYPES = [self::TYPE_STRIPE_CREDITS_TAKEN, self::TYPE_STRIPE_CREDITS_RETURNED, self::TYPE_SHORTFALL_COLLECTED, ...self::STRIPE_PLATFORM_TYPES];

    protected $fillable = [
        'employee_id', 'employer_id', 'merchant_id', 'amount_cents', 'type', 'redemption_id',
        'credit_purchase_id', 'credit_allocation_id', 'merchant_payout_id', 'description', 'decided_by', 'created_at', 'platform',
        'correction_id', 'operating_sweep_id', 'bid_program_fee_payment_id',
        'stripe_movement_id', 'stripe_shortfall_settlement_id',
    ];

    protected function casts(): array
    {
        return ['platform' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $entry) {
            $accounts = collect(self::ACCOUNT_COLUMNS)->filter(fn ($column) => $entry->{$column} !== null)->count();

            if ($accounts !== 1) {
                throw new LogicException('A ledger entry must belong to exactly one account (employee, employer, merchant or platform).');
            }

            if ($entry->platform === false) {
                throw new LogicException('The platform marker is true or empty, never false.');
            }
        });
        static::updating(fn () => throw new LogicException('Ledger entries are immutable.'));
        static::deleting(fn () => throw new LogicException('Ledger entries are immutable.'));
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function employer(): BelongsTo
    {
        return $this->belongsTo(Employer::class);
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function redemption(): BelongsTo
    {
        return $this->belongsTo(Redemption::class);
    }

    public function creditPurchase(): BelongsTo
    {
        return $this->belongsTo(CreditPurchase::class);
    }

    /** The Stripe movement (ADR 0051) this line was written for, if any: at most one line of each type. */
    public function stripeMovement(): BelongsTo
    {
        return $this->belongsTo(StripeMovement::class);
    }

    /** The shortfall settlement (ADR 0051) this line was written for, if any: at most one line of each type. */
    public function stripeShortfallSettlement(): BelongsTo
    {
        return $this->belongsTo(StripeShortfallSettlement::class);
    }

    /** The correction (ADR 0028) this line belongs to, if any. */
    public function correction(): BelongsTo
    {
        return $this->belongsTo(Correction::class);
    }

    /**
     * The entry in its employee's own history (ADR 0059). A review's entry is
     * saved with who decided and why: neither is for the employee, so those
     * two get plain words. The saved line never changes. Load `redemption`.
     */
    public function employeeDescription(): string
    {
        $at = $this->redemption?->merchant ? ' at '.$this->redemption->merchant->name : '';

        return match ($this->type) {
            self::TYPE_REVIEW_APPROVED => "Payment approved{$at}",
            self::TYPE_REVIEW_REJECTED => ($this->redemption?->isCancelled() ? 'Payment cancelled' : 'Payment not approved')."{$at}, credits returned",
            default => (string) $this->description,
        };
    }
}
