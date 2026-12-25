<?php

namespace App\Models;

use App\Enums\Role;
use App\Support\CurrentOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A person's Approve or Deny on a redemption Redemption Fraud Detection held
 * (ADR 0016), or a Cancel of a held in-person payment by its own merchant (or
 * a BID or platform admin) because the customer paid another way (ADR 0026). Append-only, at most one per
 * redemption (a unique index), so a double click or a second tab can't
 * decide twice. Keeps who decided, when, why, where the credit went, and a
 * copy of what the AI said. A cancel is not a fraud judgment.
 *
 * These are operational decisions, NOT eval labels: nothing in the fraud
 * eval (fraud_eval_cases.csv, holdout_3, /eval, adjudication) reads them.
 */
class RedemptionDecision extends Model
{
    public const APPROVE = 'approve';

    public const DENY = 'deny';

    /** The merchant (or an admin) called off a held in-person payment (ADR 0026). Credit back to the employee. */
    public const CANCEL = 'cancel';

    public const UPDATED_AT = null;

    protected $fillable = [
        'redemption_id', 'decision', 'reason', 'credit_returned_to', 'decided_by_user_id', 'decided_by_name',
        'decided_by_role', 'ai_decision', 'ai_risk_score', 'ai_scored_by', 'decided_at',
    ];

    /** The same person deciding the same again, word for word: a form sent twice (ADR 0052), not a second opinion. */
    public static function isRepeat(Redemption $redemption, User $by, string $kind, ?string $reason = null, ?string $returnsTo = null): bool
    {
        $made = self::where('redemption_id', $redemption->id)->first();

        return $made !== null && $made->decided_by_user_id === $by->id && $made->decision === $kind
            && ($reason === null || $made->reason === trim($reason)) && $made->credit_returned_to === $returnsTo;
    }

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'backfilled' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $decision) {
            $person = User::find($decision->decided_by_user_id);

            if (! in_array($decision->decision, [self::APPROVE, self::DENY, self::CANCEL], true) || trim((string) $decision->reason) === '') {
                throw new LogicException('A redemption decision needs approve, deny or cancel and a reason.');
            }

            if ($decision->decision === self::CANCEL) {
                if ($person === null || ! self::mayCancel($person, Redemption::findOrFail($decision->redemption_id))) {
                    throw new LogicException('Only the merchant of a held in-person payment, or a BID or platform admin, may cancel it.');
                }
            } elseif ($person === null || ! $person->hasRole(Role::BidAdmin, Role::PlatformAdmin)) {
                throw new LogicException('A redemption decision must be made by a person: a BID admin or platform admin.');
            }
        });
        static::updating(fn () => throw new LogicException('Redemption decisions are append-only.'));
        static::deleting(fn () => throw new LogicException('Redemption decisions are append-only.'));
    }

    public function redemption(): BelongsTo
    {
        return $this->belongsTo(Redemption::class);
    }

    public function isApproval(): bool
    {
        return $this->decision === self::APPROVE;
    }

    public function isCancel(): bool
    {
        return $this->decision === self::CANCEL;
    }

    /**
     * Cancel (ADR 0026): only an in-person payment, and only its own merchant's
     * login, or a BID or platform admin. Never the employee: they ask the shop.
     * Approving and denying stay BID and platform admins only. A BID admin
     * cancels only at a merchant in their own district (ADR 0047 step 2).
     * Whether it's still held is checked when deciding.
     */
    public static function mayCancel(User $person, Redemption $redemption): bool
    {
        if (! $redemption->isInPerson() || $person->isReadOnly()) {
            return false;
        }

        return match ($person->actingRole()) {
            Role::Merchant => $person->merchant?->id === $redemption->merchant_id,
            Role::PlatformAdmin => true,
            Role::BidAdmin => app(CurrentOrganization::class)->managesDistrict($person, self::districtOf($redemption)),
            default => false,
        };
    }

    private static function districtOf(Redemption $redemption): ?int
    {
        $id = Merchant::whereKey($redemption->merchant_id)->value('district_id');

        return $id === null ? null : (int) $id;
    }

    /** "BID admin S.T.": the role and initials, for audit trails. Backfilled rows have no role. */
    public function deciderLabel(): string
    {
        $role = $this->decided_by_role ? Role::from($this->decided_by_role)->label().' ' : '';

        return $role.User::initialsOf($this->decided_by_name);
    }
}
