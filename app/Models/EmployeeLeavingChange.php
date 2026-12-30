<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One time HR marked someone as left, or as back (ADR 0061): who, when and
 * which way. Append-only, like CreditOptOutChange. Only EmployeeLeaving writes
 * one. No reason is ever asked for or stored.
 */
class EmployeeLeavingChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['employee_id', 'left', 'changed_by_user_id'];

    protected function casts(): array
    {
        return ['left' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Leaving changes are an audit log and never edited.'));
        static::deleting(fn () => throw new LogicException('Leaving changes are an audit log and never deleted.'));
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
