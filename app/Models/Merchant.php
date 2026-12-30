<?php

namespace App\Models;

use App\Enums\Role;
use App\Services\Districts\DemoWorld;
use App\Services\Districts\DistrictRules;
use App\Services\Eligibility\MerchantCandidates;
use App\Support\DemoMailGuard;
use App\Support\MerchantGroups;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SandboxBuildingsSeeder;
use Database\Seeders\SandboxSecondDistrictSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Merchant extends Model
{
    protected $fillable = [
        'name', 'category', 'address', 'user_id', 'stripe_account_id', 'stripe_onboarding_key',
        'stripe_details_submitted', 'stripe_payouts_enabled', 'stripe_transfers_active', 'stripe_synced_at',
        'stripe_set_up_by_platform', 'stripe_tos_accepted_at', 'district_id', 'latitude', 'longitude', 'district_approved_at',
        'district_approved_by_user_id', 'live_at', 'is_demo', 'legal_name', 'licence_number',
    ];

    /** A sole trader's legal name is a person's name: never in JSON by accident (ADR 0058, LegalNamePrivacyTest). */
    protected $hidden = ['legal_name', 'licence_number'];

    protected function casts(): array
    {
        return [
            'stripe_details_submitted' => 'boolean',
            'stripe_payouts_enabled' => 'boolean',
            'stripe_transfers_active' => 'boolean',
            'stripe_synced_at' => 'datetime',
            'stripe_set_up_by_platform' => 'boolean',
            'stripe_tos_accepted_at' => 'datetime',
            'district_approved_at' => 'datetime',
            'live_at' => 'datetime',
            'confirmation_needed_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'suspended_at' => 'datetime',
            'payouts_paused_at' => 'datetime',
            'left_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    /**
     * An approved merchant's location must be inside its district, however it
     * is saved (ADR 0031), and it is always the same world (demo or real) as
     * its district (ADR 0047 step 3).
     */
    protected static function booted(): void
    {
        static::saving(function (Merchant $merchant) {
            DemoWorld::sync($merchant);
            DistrictRules::guardSave($merchant);
        });
    }

    /** Merchants placed in $district (ADR 0047 §2.3), approved and live or not. */
    public function scopeInDistrict(Builder $query, District|int $district): void
    {
        $query->where('district_id', $district instanceof District ? $district->id : $district);
    }

    /** Placed in a district, approved there and live (ADR 0047 step 7: only these get a login invite). */
    public function scopeApprovedAndLive(Builder $query): void
    {
        $query->whereNotNull('district_id')->whereNotNull('district_approved_at')->whereNotNull('live_at');
    }

    public function isApprovedAndLive(): bool
    {
        return $this->district_id !== null && $this->district_approved_at !== null && $this->live_at !== null;
    }

    /** Approved, live, and neither suspended nor closed (ADR 0058): employees can spend here now. */
    public function scopeTakingSales(Builder $query): void
    {
        $query->approvedAndLive()->whereNull('suspended_at')->whereNull('left_at');
    }

    public function isTakingSales(): bool
    {
        return $this->isApprovedAndLive() && $this->suspended_at === null && $this->left_at === null;
    }

    /** Where the shop stands, in a word or two. */
    public function statusLabel(): string
    {
        return match (true) {
            $this->left_at !== null => 'Closed',
            $this->suspended_at !== null => 'Suspended',
            $this->isApprovedAndLive() => 'Live',
            $this->isSettingUp() => 'Setting up',
            default => 'Not approved',
        };
    }

    /** Approved for its district and not live yet: still setting up Stripe payouts. True with or without its application, which is deleted after a while. */
    public function isSettingUp(): bool
    {
        return $this->district_id !== null && $this->district_approved_at !== null && $this->live_at === null && $this->left_at === null;
    }

    /** The shops isSettingUp() is true for. */
    public function scopeSettingUp(Builder $query): void
    {
        $query->whereNotNull('district_id')->whereNotNull('district_approved_at')->whereNull('live_at')->whereNull('left_at');
    }

    /**
     * True when a login that still has access runs this shop: merchants.user_id
     * names a login with an active merchant membership for it. One login per
     * shop (the merchant pages read merchants.user_id).
     */
    public function hasActiveLogin(): bool
    {
        return $this->user_id !== null && OrganizationMembership::matching($this->user_id, OrganizationMembership::TYPE_MERCHANT, $this->id, Role::Merchant->value)
            ->active()->exists();
    }

    /**
     * Merchants where this employee's credits may be spent (DistrictRules::mayRedeem):
     * approved, live, not suspended or closed, in the employer's program district, and of the same
     * world (demo or real, ADR 0047 step 3). An employer with no district
     * gets none (ADR 0047 step 2), never every district's.
     */
    public function scopeRedeemableFor(Builder $query, Employee $employee): void
    {
        $employer = $employee->employer()->first(['district_id', 'is_demo']);

        if ($employer?->district_id === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where('district_id', $employer->district_id)->takingSales()
            ->where('is_demo', (bool) $employer->is_demo);
    }

    /** Its display group (Food & drink, Shops, Services, Health & fitness). Display only, never sent to the AI. */
    public function groupLabel(): string
    {
        return MerchantGroups::labelFor((string) $this->category);
    }

    /** The district it is approved in (ADR 0031), if any. */
    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    /** The login that runs this business (the merchant role), if any. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(Redemption::class);
    }

    /** Its menu, in menu order (ADR 0023). Only the demo merchants have one. */
    public function products(): HasMany
    {
        return $this->hasMany(MerchantProduct::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Only the fictional demo merchants may have products: a name in
     * DatabaseSeeder::DEMO_MERCHANTS and never a real candidate's name.
     */
    public function mayHaveProducts(): bool
    {
        $name = mb_strtolower($this->name);

        // The sandbox's second demo district has its own fictional menus (ADR 0047 step 4).
        return in_array($this->name, [...array_column(DatabaseSeeder::DEMO_MERCHANTS, 0), ...SandboxSecondDistrictSeeder::merchantNames(), ...array_column(SandboxBuildingsSeeder::SHOPS, 0)], true)
            && ! in_array($name, array_map(fn ($c) => mb_strtolower($c['name']), MerchantCandidates::load()), true);
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(CreditLedgerEntry::class);
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(MerchantPayout::class);
    }

    /**
     * Cleared redemptions not yet paid out, computed from the ledger. Held
     * redemptions are not in it: no money is owed until a redemption clears.
     */
    public function payableCents(): int
    {
        return (int) $this->ledgerEntries()->sum('amount_cents');
    }

    /**
     * The part of payableCents() that will be paid by a Stripe transfer:
     * Stripe-funded cleared redemptions not yet transferred (ADR 0015), and
     * exactly what was reversed in the Stripe Dashboard since (ADR 0051), less
     * what a "Pay again" took over: its own row counts from then on.
     */
    public function owedViaStripeCents(): int
    {
        return (int) $this->payouts()->whereIn('status', MerchantPayout::UNSENT_STATUSES)->sum('amount_cents')
            + (int) $this->ledgerEntries()->where('type', CreditLedgerEntry::TYPE_PAYOUT_REVERSED)->sum('amount_cents')
            - (int) $this->payouts()->whereHas('repayment')->sum('amount_cents');
    }

    /** The rest of what is owed: seeded or simulated history, never sent to Stripe. */
    public function owedSimulatedCents(): int
    {
        return $this->payableCents() - $this->owedViaStripeCents();
    }

    /** Finished Stripe onboarding: Stripe says it can receive transfers. */
    public function isStripeOnboarded(): bool
    {
        return $this->stripe_account_id !== null && $this->stripe_transfers_active === true;
    }

    /**
     * Stripe requires a contact email on a v2 account that receives transfers.
     * Fictional for the demo merchants; a demo login's address is never handed
     * to Stripe (DemoMailGuard). Only read when an account is created.
     */
    public function stripeContactEmail(): string
    {
        $email = $this->user?->email;

        return $email !== null && ! DemoMailGuard::isBlocked($email) ? $email : 'merchant-'.$this->id.'@example.com';
    }

    /** not_started | in_progress | complete, for badges. */
    public function stripeOnboardingStatus(): string
    {
        return match (true) {
            $this->stripe_account_id === null => 'not_started',
            $this->isStripeOnboarded() => 'complete',
            default => 'in_progress',
        };
    }

    /** Shown wherever a merchant's Stripe status is, so a platform-made demo account is never passed off as self-onboarded. */
    public const PLATFORM_SETUP_LABEL = 'Demo account set up by Local Goods in test mode';

    public function stripeOnboardingLabel(): string
    {
        if ($this->stripe_set_up_by_platform && $this->stripe_account_id !== null) {
            return $this->isStripeOnboarded() ? self::PLATFORM_SETUP_LABEL : self::PLATFORM_SETUP_LABEL.' (Stripe is still checking it)';
        }

        return match ($this->stripeOnboardingStatus()) {
            'not_started' => 'Not connected to Stripe',
            'complete' => 'Stripe onboarding complete',
            default => $this->stripe_details_submitted ? 'Stripe is checking the details' : 'Stripe onboarding started, not finished',
        };
    }
}
