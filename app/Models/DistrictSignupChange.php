<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * The platform admin opening or closing a district to employer sign-up
 * (ADR 0047 step 8) or to merchant applications (step 9, `kind`): who, when
 * and why. Append-only; only DistrictSignupSettings writes one (and the
 * step-9 migration, which opened the demo district with no person named).
 */
class DistrictSignupChange extends Model
{
    public const UPDATED_AT = null;

    public const OPENED = 'opened';

    public const CLOSED = 'closed';

    public const KIND_EMPLOYER = 'employer';

    public const KIND_MERCHANT = 'merchant';

    protected $fillable = ['district_id', 'kind', 'action', 'reason', 'changed_by_user_id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('District sign-up changes are an audit log and never edited.'));
        static::deleting(fn () => throw new LogicException('District sign-up changes are an audit log and never deleted.'));
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }
}
