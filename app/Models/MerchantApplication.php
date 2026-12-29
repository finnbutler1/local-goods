<?php

namespace App\Models;

use App\Services\Districts\ShopConfirmations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A shop's request to join Local Goods (ADR 0031). Only
 * MerchantApplications changes its status, one step at a time, and logs
 * each step in merchant_application_events. The AI's eligibility
 * suggestion is stored here; a BID admin decides.
 */
class MerchantApplication extends Model
{
    public const APPLIED = 'applied';

    public const ELIGIBILITY_CHECKED = 'eligibility_checked';

    public const BID_APPROVED = 'bid_approved';

    public const DECLINED = 'declined';

    public const STRIPE_ONBOARDING = 'stripe_onboarding';

    public const LIVE = 'live';

    /** The five steps shown to the applicant, in order. Declined ends the line at step 3. */
    public const STEPS = [
        self::APPLIED => 'Applied',
        self::ELIGIBILITY_CHECKED => 'Eligibility check',
        self::BID_APPROVED => 'BID approval',
        self::STRIPE_ONBOARDING => 'Stripe payouts set up',
        self::LIVE => 'Live',
    ];

    /** The categories Merchant Eligibility Matching knows (its prompt's grouping). */
    public const CATEGORIES = ['cafe' => 'Cafe', 'restaurant' => 'Restaurant', 'retail' => 'Retail', 'salon' => 'Salon', 'fitness' => 'Fitness'];

    public const SAMPLE_LABEL = 'Fictional sample application';

    public const APPLICANT_LABEL = 'Applicant — not a Local Goods participant yet.';

    protected $fillable = [
        'business_name', 'address', 'category', 'contact_email', 'independence_answer', 'status', 'status_token_hash',
        'prototype_acknowledged_at', 'district_id', 'is_sample',
        'legal_name', 'licence_number', 'applicant_name', 'applicant_role', 'phone', 'location_count', 'is_franchise', 'outside_control', 'dc_area_based',
        'previous_application_id',
    ];

    /** The names and contacts too, so they are never in JSON by accident. */
    protected $hidden = ['status_token_hash', 'legal_name', 'licence_number', 'applicant_name', 'contact_email', 'phone'];

    protected function casts(): array
    {
        return [
            'prototype_acknowledged_at' => 'datetime',
            'inside_district' => 'boolean',
            'ai_eligible' => 'boolean',
            'ai_confidence' => 'float',
            'ai_needs_review' => 'boolean',
            'is_sample' => 'boolean',
            'location_count' => 'integer',
            'is_franchise' => 'boolean',
            'outside_control' => 'boolean',
            'dc_area_based' => 'boolean',
            'email_confirmed_at' => 'datetime',
            'correction_requested_at' => 'datetime',
        ];
    }

    /** Applications to join $district (ADR 0047 §2.3). */
    public function scopeInDistrict(Builder $query, District|int $district): void
    {
        $query->where('district_id', $district instanceof District ? $district->id : $district);
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(MerchantApplicationEvent::class)->orderBy('id');
    }

    public function statements(): HasMany
    {
        return $this->hasMany(MerchantApplicationStatement::class)->orderBy('id');
    }

    public function checks(): HasMany
    {
        return $this->hasMany(MerchantApplicationCheck::class)->orderBy('id');
    }

    /** The signature that counts: a correction needs a new one (ADR 0058). None on the samples and on applications from before. */
    public function statement(): ?MerchantApplicationStatement
    {
        return $this->statements()->reorder()->latest('id')->first();
    }

    /** The declined application this one follows, while it still exists. */
    public function previous(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_application_id');
    }

    /** Waiting for a decision: the shop may still correct its answers, and the reviewer may still decide. */
    public function isOpen(): bool
    {
        return in_array($this->status, [self::APPLIED, self::ELIGIBILITY_CHECKED], true);
    }

    /** From before ADR 0058: the shop still has to answer the new questions and sign. */
    public function lacksAnswers(): bool
    {
        return ! $this->is_sample && $this->isOpen() && ! $this->statements()->exists();
    }

    /** "(202) 555-0134" */
    public function phoneLabel(): ?string
    {
        return $this->phone === null ? null : preg_replace('/^(\d{3})(\d{3})(\d{4})$/', '($1) $2-$3', $this->phone);
    }

    /** Stripe can pay the shop, and a person at Local Goods checks it before it goes live (ADR 0058). */
    public function waitsForLocalGoods(): bool
    {
        return $this->status === self::STRIPE_ONBOARDING && $this->merchant?->confirmation_needed_at !== null;
    }

    /** Its shop left Local Goods, or is suspended (ADR 0058). The status page says so in place of "live". */
    public function shopStopped(): bool
    {
        return $this->merchant?->left_at !== null || $this->merchant?->suspended_at !== null;
    }

    /** 1 to 5, the step the applicant is on now (waiting for it, or done at 5). */
    public function stepNumber(): int
    {
        return match ($this->status) {
            self::APPLIED => 2,
            self::ELIGIBILITY_CHECKED, self::DECLINED => 3,
            self::BID_APPROVED => 4,
            self::STRIPE_ONBOARDING => $this->waitsForLocalGoods() ? 5 : 4,
            self::LIVE => 5,
            default => 1,
        };
    }

    /** "Step 3 of 5: waiting for BID approval." */
    public function stepSentence(): string
    {
        if ($this->shopStopped()) {
            return $this->merchant->left_at !== null ? 'This shop is closed on Local Goods.' : 'This shop is suspended.';
        }

        return match ($this->status) {
            self::APPLIED => 'Step 2 of 5: waiting for the eligibility check.',
            self::ELIGIBILITY_CHECKED => 'Step 3 of 5: waiting for BID approval.',
            self::DECLINED => 'Step 3 of 5: the BID declined this application.',
            self::BID_APPROVED => 'Step 4 of 5: approved. Set up payouts with Stripe.',
            self::STRIPE_ONBOARDING => $this->waitsForLocalGoods() ? 'Step 5 of 5: Local Goods is checking your shop.' : 'Step 4 of 5: finishing Stripe payouts set-up.',
            self::LIVE => 'Step 5 of 5: live. Employees can spend credits here.',
            default => 'Step 1 of 5.',
        };
    }

    /** Who acts next, and what the shop has to do, in plain words. @return array{who: string, what: string} */
    public function nextStep(): array
    {
        $nothing = 'Nothing. Keep this link and check back.';

        return match (true) {
            $this->shopStopped() => ['who' => $this->merchant->left_at !== null ? 'Nobody' : 'The BID or Local Goods', 'what' => 'Nothing. Log in to see why, and what you are owed.'],
            $this->isOpen() && $this->correction_note !== null => ['who' => 'You', 'what' => 'Correct what is asked below, and sign again.'],
            $this->lacksAnswers() => ['who' => 'You', 'what' => 'Answer the new questions below, and sign.'],
            $this->status === self::APPLIED => ['who' => 'The BID', 'what' => $nothing],
            $this->status === self::ELIGIBILITY_CHECKED => ['who' => 'The BID', 'what' => $nothing],
            $this->status === self::DECLINED => ['who' => 'You, if you want to', 'what' => 'Read why below. You can apply again.'],
            $this->waitsForLocalGoods() => ShopConfirmations::noteFor($this->merchant) === null
                ? ['who' => 'Local Goods', 'what' => 'Nothing. A person looks at your details before your shop goes live.']
                : ['who' => 'You', 'what' => 'Read our note below, and write to us.'],
            $this->status === self::LIVE => ['who' => 'Nobody', 'what' => 'Nothing. Employees can spend credits at your shop.'],
            default => ['who' => 'You', 'what' => 'Sign in below and set up payouts with Stripe.'],
        };
    }

    public function statusLabel(): string
    {
        if ($this->shopStopped()) {
            return $this->merchant->statusLabel();
        }

        return match ($this->status) {
            self::APPLIED => 'Waiting for the eligibility check',
            self::ELIGIBILITY_CHECKED => 'Waiting for BID approval',
            self::BID_APPROVED => 'Approved, payouts not set up',
            self::DECLINED => 'Declined',
            self::STRIPE_ONBOARDING => $this->waitsForLocalGoods() ? 'Waiting for Local Goods\' check' : 'Setting up Stripe payouts',
            self::LIVE => 'Live',
            default => $this->status,
        };
    }

    /** "f…@example.com": who it is, without the address, for anyone who isn't an admin. */
    public function maskedEmail(): string
    {
        [$local, $domain] = array_pad(explode('@', $this->contact_email, 2), 2, '');

        return mb_substr($local, 0, 1).'…@'.$domain;
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst($this->category);
    }
}
