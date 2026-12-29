<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Employee extends Model
{
    protected $fillable = ['employer_id', 'display_name', 'user_id'];

    protected function casts(): array
    {
        // Set and cleared only by CreditOptOut (ADR 0046), never mass-assigned.
        return ['credits_opted_out_at' => 'datetime'];
    }

    /** True when the employee chose to stop receiving credits (ADR 0046). Credits already given stay theirs. */
    public function hasOptedOutOfCredits(): bool
    {
        return $this->credits_opted_out_at !== null;
    }

    /** Employees who receive credits: everyone who hasn't opted out. */
    public function scopeReceivingCredits(Builder $query): void
    {
        $query->whereNull('credits_opted_out_at');
    }

    public function creditOptOutChanges(): HasMany
    {
        return $this->hasMany(CreditOptOutChange::class);
    }

    public function employer(): BelongsTo
    {
        return $this->belongsTo(Employer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(CreditLedgerEntry::class);
    }

    public function creditAllocations(): HasMany
    {
        return $this->hasMany(CreditAllocation::class);
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(Redemption::class);
    }

    /**
     * "Hayden Marsh" becomes "H.M.". Outside the employee's own wallet,
     * pages show this, never the full name (ADR 0014).
     */
    public function initials(): string
    {
        $name = trim(preg_replace('/\s*\(.*?\)\s*/u', ' ', $this->display_name));

        return collect(preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn (string $word) => mb_strtoupper(mb_substr($word, 0, 1)).'.')
            ->implode('');
    }

    /** Initials plus a staff number, e.g. "H.M. · #014", so two people with the same initials can be told apart. */
    public function publicLabel(): string
    {
        return $this->initials().' · '.$this->publicNumber();
    }

    /** The staff number on its own, e.g. "#014" (the payroll report's Employee ID). */
    public function publicNumber(): string
    {
        return '#'.str_pad((string) $this->id, 3, '0', STR_PAD_LEFT);
    }

    /**
     * The balance is always computed from the ledger, never stored.
     */
    public function balanceCents(): int
    {
        return (int) $this->ledgerEntries()->sum('amount_cents');
    }
}
