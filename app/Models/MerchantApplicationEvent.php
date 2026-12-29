<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One step of a merchant application (ADR 0031): from, to, who, when and
 * why. Append-only; only MerchantApplications writes one.
 */
class MerchantApplicationEvent extends Model
{
    public const UPDATED_AT = null;

    public const ACTOR_APPLICANT = 'applicant';

    public const ACTOR_STAFF = 'staff';

    public const ACTOR_STRIPE = 'stripe';

    public const ACTOR_SEED = 'seed';

    protected $fillable = ['merchant_application_id', 'from_status', 'to_status', 'actor', 'actor_user_id', 'reason', 'checklist', 'created_at'];

    protected function casts(): array
    {
        return ['checklist' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Application steps are an audit log and never edited.'));
        static::deleting(fn () => throw new LogicException('Application steps are an audit log and never deleted.'));
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(MerchantApplication::class, 'merchant_application_id');
    }

    public function actorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /** What happened, for the history lists. A correction asked for leaves the application on its step (ADR 0058). */
    public function title(): string
    {
        return match (true) {
            $this->from_status === $this->to_status && $this->actor === self::ACTOR_STAFF => 'Correction asked for',
            $this->from_status === $this->to_status && $this->actor === self::ACTOR_STRIPE => 'Stripe payouts ready',
            $this->to_status === MerchantApplication::APPLIED && $this->from_status !== null => 'Answers corrected',
            default => MerchantApplication::STEPS[$this->to_status] ?? 'Declined',
        };
    }

    /** Who, as the applicant sees it: staff by initials only. */
    public function actorLabel(): string
    {
        return match ($this->actor) {
            self::ACTOR_APPLICANT => 'You (the applicant)',
            self::ACTOR_STRIPE => 'Stripe',
            self::ACTOR_SEED => 'Demo seed',
            default => $this->actorUser ? User::initialsOf($this->actorUser->name).' ('.$this->actorUser->accountTypeLabel().')' : 'Local Goods staff',
        };
    }
}
