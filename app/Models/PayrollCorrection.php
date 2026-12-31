<?php

namespace App\Models;

use App\Enums\PayrollCorrectionKind;
use App\Enums\TaxCover;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Something payroll needs to know after a gift (ADR 0065). It moves no
 * credits. Append-only: a mistake is cancelled by a new row that points at
 * it (cancels_id). Written only by App\Services\Payroll\PayrollCorrections.
 */
class PayrollCorrection extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A payroll correction is never edited. Cancel it with a new row.'));
        static::deleting(fn () => throw new LogicException('A payroll correction is never deleted. Cancel it with a new row.'));
    }

    protected function casts(): array
    {
        return ['kind' => PayrollCorrectionKind::class, 'old_cover' => TaxCover::class, 'new_cover' => TaxCover::class, 'repaid_on' => 'date:Y-m-d'];
    }

    public function gift(): BelongsTo
    {
        return $this->belongsTo(CreditAllocation::class, 'credit_allocation_id');
    }

    public function cancels(): BelongsTo
    {
        return $this->belongsTo(self::class, 'cancels_id');
    }

    /** The day HR recorded it, in DC. It decides which payroll file it is in. */
    public function recordedOn(): Carbon
    {
        return $this->created_at->copy()->setTimezone(config('fraud.timezone'));
    }
}
