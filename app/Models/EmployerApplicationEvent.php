<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One step of an employer application (ADR 0047 step 8): from, to, who,
 * when and why. Append-only; only EmployerApplications writes one.
 */
class EmployerApplicationEvent extends Model
{
    public const UPDATED_AT = null;

    public const ACTOR_APPLICANT = 'applicant';

    public const ACTOR_STAFF = 'staff';

    protected $fillable = ['employer_application_id', 'from_status', 'to_status', 'actor', 'actor_user_id', 'reason', 'created_at'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Application steps are an audit log and never edited.'));
        static::deleting(fn () => throw new LogicException('Application steps are an audit log and never deleted.'));
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(EmployerApplication::class, 'employer_application_id');
    }

    public function actorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /** Who, as the applicant sees it: staff by initials only. */
    public function actorLabel(): string
    {
        return match ($this->actor) {
            self::ACTOR_APPLICANT => 'You (the applicant)',
            default => $this->actorUser ? User::initialsOf($this->actorUser->name).' (district reviewer)' : 'Local Goods staff',
        };
    }
}
