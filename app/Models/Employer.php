<?php

namespace App\Models;

use App\Enums\Occasion;
use App\Enums\OrganizationKind;
use App\Services\Districts\DemoWorld;
use App\Services\Reports\ReturnedCredit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Employer extends Model
{
    protected $fillable = [
        'district_id', 'name', 'monthly_allowance_cents', 'staff_count',
        'monthly_budget_cents', 'welcome_cents', 'birthday_cents', 'recognition_cents', 'is_demo',
        'move_in_cents', 'renewal_cents', 'referral_cents',
    ];   // never `kind`: only the sandbox's own builder makes a building (ADR 0062, BuildingsOnlyInTheSandboxTest)

    protected function casts(): array
    {
        return ['is_demo' => 'boolean'];
    }

    /** Always the same world (demo or real) as its district (ADR 0047 step 3). */
    protected static function booted(): void
    {
        static::saving(fn (Employer $employer) => DemoWorld::sync($employer));
    }

    /** An employer, or a residential building (ADR 0062). */
    public function organizationKind(): OrganizationKind
    {
        return OrganizationKind::tryFrom((string) $this->getAttribute('kind')) ?? OrganizationKind::Employer;
    }

    public function isBuilding(): bool
    {
        return $this->organizationKind() === OrganizationKind::Building;
    }

    /** Employers whose credit program runs in $district (ADR 0047 §2.3). */
    public function scopeInDistrict(Builder $query, District|int $district): void
    {
        $query->where('district_id', $district instanceof District ? $district->id : $district);
    }

    /** The district its credit program runs in (ADR 0031): credits are spent only at approved, live merchants there. */
    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    /** The sign-up application this employer came from, if any (ADR 0047 step 8). */
    public function application(): HasOne
    {
        return $this->hasOne(EmployerApplication::class);
    }

    /** Every acceptance of the employer terms, oldest first (ADR 0047 step 8). */
    public function termsAcceptances(): HasMany
    {
        return $this->hasMany(EmployerTermsAcceptance::class)->orderBy('id');
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(CreditLedgerEntry::class);
    }

    public function creditPurchases(): HasMany
    {
        return $this->hasMany(CreditPurchase::class);
    }

    public function creditAllocations(): HasMany
    {
        return $this->hasMany(CreditAllocation::class);
    }

    /** What this occasion gives each employee, or null when the program has it switched off. */
    public function occasionCents(Occasion $occasion): ?int
    {
        $cents = $this->{$occasion->column()};

        return $cents === null ? null : (int) $cents;
    }

    /** @return list<Occasion> Monthly plus every optional occasion of its kind that has an amount. */
    public function activeOccasions(): array
    {
        return array_values(array_filter($this->organizationKind()->occasions(), fn (Occasion $o) => $this->occasionCents($o) !== null));
    }

    /**
     * Credits bought but not yet handed to employees, computed from the ledger.
     */
    public function balanceCents(): int
    {
        return (int) $this->ledgerEntries()->sum('amount_cents');
    }

    /**
     * What its own pages call "ready to give": the balance less credit that
     * came back from a payment that wasn't approved and may not show yet
     * (ReturnedCredit). Everything it reads, gives or asks back uses this;
     * Local Goods' own pages and money checks use balanceCents().
     */
    public function readyCents(): int
    {
        $balance = $this->balanceCents();
        $heldBack = (new ReturnedCredit($this))->heldBackCents;

        return $heldBack === 0 ? $balance : max(0, $balance - $heldBack);
    }

    /** Corrections asked for by this employer: refunds of unspent credits (ADR 0028). */
    public function corrections(): HasMany
    {
        return $this->hasMany(Correction::class);
    }

    /** The newest correction asked for about this, shown on it. */
    public function latestCorrection(): HasOne
    {
        return $this->hasOne(Correction::class)->latestOfMany();
    }
}
