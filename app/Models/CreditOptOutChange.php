<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One time an employee stopped or started receiving credits (ADR 0046): who,
 * when and which way. Append-only, like DistrictProgramChange. Only
 * CreditOptOut writes one. No reason is ever asked for or stored.
 */
class CreditOptOutChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['employee_id', 'opted_out', 'changed_by_user_id'];

    protected function casts(): array
    {
        return ['opted_out' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Credit opt-out changes are an audit log and never edited.'));
        static::deleting(fn () => throw new LogicException('Credit opt-out changes are an audit log and never deleted.'));
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }
}
