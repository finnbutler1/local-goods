<?php

namespace App\Models;

use App\Enums\Role;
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
        // left_at only by EmployeeLeaving (ADR 0061).
        return ['credits_opted_out_at' => 'datetime', 'left_at' => 'datetime'];
    }

    /** True when the employee chose to stop receiving credits (ADR 0046). Credits already given stay theirs. */
    public function hasOptedOutOfCredits(): bool
    {
        return $this->credits_opted_out_at !== null;
    }

    /** HR marked them as left (ADR 0061): no new gifts; the wallet and its credits stay theirs. */
    public function hasLeft(): bool
    {
        return $this->left_at !== null;
    }

    /** They have a login, but their access was removed, so they couldn't reach a gift. */
    public function isCutOff(): bool
    {
        return $this->user_id !== null
            && OrganizationMembership::matching($this->user_id, OrganizationMembership::TYPE_EMPLOYER, $this->employer_id, Role::Employee->value)->active()->doesntExist();
    }

    /** Works here now: hasn't left, and their access wasn't removed. A payroll number is unique among these people (ADR 0065). */
    public function isCurrent(): bool
    {
        return ! $this->hasLeft() && ! $this->isCutOff();
    }

    /** "Everyone enrolled": not opted out, not left, and able to reach the credits. CreditLedger::allocate refuses the same people. */
    public function scopeReceivingCredits(Builder $query): void
    {
        $query->whereNull('credits_opted_out_at')->whereNull('left_at')
            ->where(fn (Builder $q) => $q->whereNull('user_id')->orWhereExists(fn ($m) => $m->selectRaw('1')->from('organization_memberships')
                ->whereColumn('organization_memberships.user_id', 'employees.user_id')->whereColumn('organization_memberships.organization_id', 'employees.employer_id')
                ->where('organization_type', OrganizationMembership::TYPE_EMPLOYER)->where('role', Role::Employee->value)->whereNull('revoked_at')));
    }

    /** Their monthly amount group, or null: the standard amount. Set only by EmployeeGroups (ADR 0061). */
    public function group(): BelongsTo
    {
        return $this->belongsTo(EmployeeGroup::class, 'employee_group_id');
    }

    public function monthlyCents(): int
    {
        return $this->group?->monthly_cents ?? $this->employer->monthly_allowance_cents;
    }

    public function leavingChanges(): HasMany
    {
        return $this->hasMany(EmployeeLeavingChange::class);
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

    /** Their payments a person still has to look at, oldest first. */
    public function waitingPayments(): HasMany
    {
        return $this->redemptions()->with('merchant')->where('status', Redemption::STATUS_UNDER_REVIEW)->oldest()->oldest('id');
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
