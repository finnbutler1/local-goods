<?php

namespace App\Models;

use App\Enums\Role;
use App\Services\Corrections\CorrectionLimits;
use App\Services\Fraud\FraudVerdict;
use App\Support\Money;
use App\Support\PaymentLimits;
use App\Support\TaxBreakdown;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Redemption extends Model
{
    public const STATUS_APPROVED = 'approved';

    public const STATUS_UNDER_REVIEW = 'under_review';

    /** Denied by a person after a hold (shown as "Denied"; the stored value predates the word). */
    public const STATUS_REJECTED = 'rejected';

    /** Ordered ahead and shown at the counter (the wallet's "Order to go" tab). */
    public const CHANNEL_TO_GO = 'to_go';

    /** Paid at the counter with a pay code the merchant confirmed (ADR 0026). */
    public const CHANNEL_IN_PERSON = 'in_person';

    protected $fillable = [
        'employee_id', 'merchant_id', 'amount_cents', 'status', 'risk_score',
        'ai_decision', 'ai_explanation', 'signals', 'scored_by', 'created_at',
        'reviewed_by', 'reviewed_by_user_id', 'reviewed_at', 'channel',
        'tax_basis', 'subtotal_cents', 'tax_cents', 'tax_lines',
        'merchant_fee_bps', 'merchant_fee_fixed_cents', 'merchant_fee_cents',
        'limit_reason', 'limit_payment_cents', 'limit_daily_cents', 'limit_daily_total_cents',
    ];

    protected function casts(): array
    {
        return ['signals' => 'array', 'reviewed_at' => 'datetime', 'tax_lines' => 'array'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** Payments at a merchant in $district (ADR 0047 §2.3). */
    public function scopeInDistrict(Builder $query, District|int $district): void
    {
        $query->whereIn('merchant_id', Merchant::inDistrict($district)->select('id'));
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** What it was for, if the employee picked from the menu (ADR 0023). Display only. */
    public function items(): HasMany
    {
        return $this->hasMany(RedemptionItem::class)->orderBy('id');
    }

    /** "2× Latte, 1× Croissant", or null for a bare amount. Load items first. */
    public function itemsSummary(): ?string
    {
        return $this->items->isEmpty() ? null : $this->items->map->label()->implode(', ');
    }

    /** "LG-000123", the confirmation number shown at the counter. */
    public function reference(): string
    {
        return 'LG-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    /** The DC sales tax snapshotted on it (ADR 0027), or null for a row from before tax display. */
    public function taxBreakdown(): ?TaxBreakdown
    {
        return TaxBreakdown::fromStored($this->only(['tax_basis', 'amount_cents', 'subtotal_cents', 'tax_cents', 'tax_lines']));
    }

    /** A person's Approve or Deny, if there was one (ADR 0016). */
    public function decision(): HasOne
    {
        return $this->hasOne(RedemptionDecision::class);
    }

    /** The demo activity generator's record, if it made this (ADR 0032). Eager-load it on lists. */
    public function demoActivity(): HasOne
    {
        return $this->hasOne(DemoActivityAction::class)->where('status', DemoActivityAction::STATUS_DONE);
    }

    /** Made by the demo activity generator, not by a person (ADR 0032). */
    public function isGeneratedDemoActivity(): bool
    {
        return $this->demoActivity !== null;
    }

    /** Its Stripe-channel payout row, if it was Stripe-funded (ADR 0015). */
    public function stripePayout(): HasOne
    {
        return $this->hasOne(MerchantPayout::class);
    }

    /**
     * Redemption Fraud Detection cleared it on its own: a real AI answer of
     * "clear" and no person involved. Never true for an AI failure (always a
     * hold) or for seeded history.
     */
    public function wasClearedByAi(): bool
    {
        return $this->ai_decision === FraudVerdict::CLEAR
            && ! in_array($this->scored_by, ['fallback', 'seed'], true)
            && $this->reviewed_at === null;
    }

    /** The same as a query, for payments that went through: what the 24-hour total counts (ADR 0053). */
    public function scopeClearedWithoutAPerson(Builder $query): void
    {
        $query->where('status', self::STATUS_APPROVED)->where('ai_decision', FraudVerdict::CLEAR)
            ->whereNotIn('scored_by', ['fallback', 'seed'])->whereNull('reviewed_at');
    }

    /**
     * Inside the automatic limits saved with it (ADR 0053), worked out again
     * from the amounts rather than trusting limit_reason alone. A payment
     * made before there were limits has none saved and passes.
     */
    public function isWithinItsLimits(): bool
    {
        return $this->limit_reason === null
            && ($this->limit_payment_cents === null || $this->amount_cents <= $this->limit_payment_cents)
            && ($this->limit_daily_cents === null || $this->limit_daily_total_cents <= $this->limit_daily_cents);
    }

    public function isInPerson(): bool
    {
        return $this->channel === self::CHANNEL_IN_PERSON;
    }

    /**
     * "To go" or "In person". Display only (ADR 0026): the channel is never
     * sent to Redemption Fraud Detection.
     */
    public function channelLabel(): string
    {
        return $this->isInPerson() ? 'In person' : 'To go';
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isUnderReview(): bool
    {
        return $this->status === self::STATUS_UNDER_REVIEW;
    }

    public function isRejected(): bool
    {
        return $this->status === self::STATUS_REJECTED;
    }

    /** A held in-person payment its merchant (or an admin) called off (ADR 0026). Not a fraud denial. */
    public function isCancelled(): bool
    {
        return $this->isRejected() && $this->decision?->isCancel() === true;
    }

    /** "Cancelled by merchant" (or "Cancelled by BID admin"), or null when it wasn't cancelled. */
    public function cancelledLabel(): ?string
    {
        if (! $this->isCancelled()) {
            return null;
        }

        return 'Cancelled by '.($this->decision->decided_by_role === Role::Merchant->value ? 'merchant' : Role::from($this->decision->decided_by_role)->label());
    }

    /** Its merchant (or an admin) may still cancel it: held, in person (ADR 0026). */
    public function mayBeCancelledBy(User $person): bool
    {
        return $this->isUnderReview() && RedemptionDecision::mayCancel($person, $this);
    }

    /** What the AI decided, e.g. "hold (risk 82)". Kept apart from the person's call. */
    public function aiDecisionLabel(): string
    {
        if ($this->scored_by === 'fallback') {
            return 'automatic hold (the AI check did not complete)';
        }

        return $this->ai_decision.($this->risk_score !== null ? " (risk {$this->risk_score})" : '');
    }

    /** The automatic limit (ADR 0053) stopped it and the AI did not: the AI's own answer was clear. */
    public function stoppedOnlyByLimit(): bool
    {
        return $this->limit_reason !== null && $this->ai_decision === FraudVerdict::CLEAR;
    }

    /**
     * Why the automatic limit made it wait, or null. The dollar limits only
     * for the people who decide ($figures, the see-payment-limits gate):
     * never an employee, a merchant or a judge.
     */
    public function limitLabel(bool $figures = false): ?string
    {
        return match ($this->limit_reason) {
            null => null,
            PaymentLimits::OVER_PAYMENT => $figures ? 'over the '.Money::format($this->limit_payment_cents).' automatic limit' : 'larger payments wait for a person',
            PaymentLimits::OVER_DAILY => $figures
                ? 'over '.Money::format($this->limit_daily_cents).' in 24 hours ('.Money::format($this->limit_daily_total_cents).' with this payment)'
                : 'several payments that add up wait for a person',
            default => $figures ? 'no automatic limit was set, so every payment waits' : 'every payment waits for a person',
        };
    }

    /** For its employee and its merchant: why it waits, when it is only the limit. No fraud words and no figures. */
    public function plainWaitingReason(): ?string
    {
        return match (true) {
            ! $this->stoppedOnlyByLimit() => null,
            $this->limit_reason === PaymentLimits::NOT_SET => 'Every payment waits for a person at the BID or Local Goods to check it right now.',
            default => 'Larger payments, or several close together that add up, wait for a person at the BID or Local Goods to check them.',
        };
    }

    /** Who made the final call, e.g. "approved by Sam Taylor on Oct 12, 3:04 PM". */
    public function finalDecisionLabel(): string
    {
        if ($this->isUnderReview()) {
            return 'waiting for the BID or Local Goods';
        }

        if ($this->reviewed_by) {
            return ($this->isCancelled() ? 'cancelled at the counter' : ($this->isRejected() ? 'denied' : $this->status))." by {$this->reviewed_by} on "
                .$this->reviewed_at->setTimezone('America/New_York')->format('M j, g:i A');
        }

        return 'approved automatically: the AI cleared it';
    }

    /**
     * The path as its merchant reads it: the same steps, but never the AI's
     * risk score or a dollar limit.
     *
     * @return list<string>
     */
    public function merchantTrail(): array
    {
        return [match (true) {
            $this->scored_by === 'seed' => 'Seeded history (before AI scoring)',
            $this->scored_by === 'fallback' => 'Held because the automatic check did not finish',
            $this->ai_decision === FraudVerdict::CLEAR => 'Cleared by the automatic check',
            default => 'Held by the automatic check',
        }, ...array_slice($this->auditTrail(), 1)];
    }

    /**
     * The redemption's path, one step at a time, for the review page (a
     * merchant gets merchantTrail, with no score), e.g. ["AI held (risk 88)", "approved by BID
     * admin S.T. · Oct 17", "transferred tr_…"]. Staff by initials; the
     * employee is never named here. Load decision and stripePayout first.
     *
     * $figures: with the dollar limits, for the people who decide (limitLabel).
     *
     * @return list<string>
     */
    public function auditTrail(bool $figures = false): array
    {
        $steps = [match (true) {
            $this->scored_by === 'seed' => 'Seeded history (before AI scoring)',
            $this->scored_by === 'fallback' => 'AI check failed → automatic hold',
            $this->ai_decision === FraudVerdict::CLEAR => "AI cleared (risk {$this->risk_score})",
            default => 'AI held'.($this->risk_score !== null ? " (risk {$this->risk_score})" : ''),
        }];

        if ($this->limit_reason !== null) {
            $steps[] = $this->limitLabel($figures);
        }

        $decision = $this->decision;

        if ($decision !== null) {
            $when = $decision->decided_at->setTimezone('America/New_York')->format('M j');
            $steps[] = match (true) {
                $decision->isApproval() => 'approved',
                $decision->isCancel() => 'cancelled at the counter',
                default => 'denied',
            }.' by '.$decision->deciderLabel().' · '.$when;
        } elseif ($this->isUnderReview()) {
            $steps[] = 'waiting for the BID or Local Goods';
        }

        if ($this->isRejected()) {
            $steps[] = 'no transfer · '.Money::format($this->amount_cents).' credit back to the '.($decision?->credit_returned_to ?? 'employee');

            return $steps;
        }

        if ($this->isUnderReview()) {
            $steps[] = 'no transfer while held';

            return $steps;
        }

        $payout = $this->stripePayout;
        $steps[] = match ($payout?->status) {
            null => 'owed to the merchant, simulated (no Stripe transfer)',
            MerchantPayout::STATUS_SENT => "transferred {$payout->stripe_transfer_id}".($payout->wasReversedInStripe() ? ', '.Money::format($payout->reversedCents()).' of it reversed in Stripe, owed again' : ''),
            MerchantPayout::STATUS_UNFUNDED => 'owed to the merchant, no Stripe money to pay it from yet',
            MerchantPayout::STATUS_OWED => 'owed via Stripe, waiting for the merchant\'s onboarding',
            MerchantPayout::STATUS_PENDING => 'Stripe transfer sending',
            MerchantPayout::STATUS_FAILED => 'Stripe transfer not sent yet, still owed',
            MerchantPayout::STATUS_REVERSED => "transfer {$payout->stripe_transfer_id} reversed, ".Money::format($payout->reversedCents()).' owed again',
            default => $payout->status,
        };

        // Paid again after a reversal (ADR 0051), and again if that one was reversed too.
        for ($again = $payout?->wasReversedInStripe() ? $payout->paidAgain->all() : []; $again !== []; $again = $next) {
            $next = [];
            foreach ($again as $one) {
                $paid = $one->payout;
                $steps[] = Money::format($paid->amount_cents).(in_array($paid->status, MerchantPayout::WENT_OUT_STATUSES, true) ? " paid again {$paid->stripe_transfer_id}" : ' being paid again')
                    .($paid->wasReversedInStripe() ? ', '.Money::format($paid->reversedCents()).' of it reversed in Stripe, owed again' : '');
                array_push($next, ...$paid->paidAgain->all());
            }
        }

        // Refunds a platform admin approved (ADR 0028), oldest first. Requests not approved aren't money steps.
        foreach ($this->corrections()->with('decidedBy')->whereIn('status', Correction::COUNTED_STATUSES)->orderBy('id')->get() as $refund) {
            $by = $refund->decidedBy ? User::initialsOf($refund->decidedBy->name) : 'Local Goods';
            $steps[] = match ($refund->status) {
                Correction::STATUS_COMPLETED => 'refunded '.$refund->amountLabel().' by '.$by.' · '.$refund->completed_at->setTimezone('America/New_York')->format('M j'),
                Correction::STATUS_FAILED => 'refund of '.$refund->amountLabel().' approved by '.$by.', not through yet',
                default => 'refund of '.$refund->amountLabel().' approved by '.$by.', waiting for Stripe',
            };
        }

        return $steps;
    }

    /** Cleared and not yet refunded in full, so its employee or merchant may ask for a refund (ADR 0028). */
    public function mayAskForRefund(): bool
    {
        return $this->isApproved() && CorrectionLimits::redemptionLeftCents($this) > 0;
    }

    /** Refunds asked for about this redemption (ADR 0028). */
    public function corrections(): HasMany
    {
        return $this->hasMany(Correction::class)->where('type', Correction::TYPE_REDEMPTION_REFUND);
    }

    /** The newest refund asked for about this, shown on it. */
    public function latestCorrection(): HasOne
    {
        return $this->hasOne(Correction::class)->where('type', Correction::TYPE_REDEMPTION_REFUND)->latestOfMany();
    }
}
