<?php

namespace App\Models;

use App\Enums\AlertKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One problem worth an urgent email (ADR 0055), from its start until it is
 * fixed. "open_key" says which problem and is emptied when it is fixed, so
 * the database allows only one open row for each. Written only by
 * App\Services\Alerts\AlertProblems and AlertSender.
 */
class AlertProblem extends Model
{
    public const URGENT = 'urgent';

    /** A repeated app error past the day's limit: only in the daily summary. */
    public const SUMMARY_ONLY = 'summary';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'kind' => AlertKind::class,
            'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime', 'clear_since' => 'datetime', 'fixed_at' => 'datetime',
        ];
    }

    /** The email that told about its start, once claimed. */
    public function startEmail(): BelongsTo
    {
        return $this->belongsTo(AlertSend::class, 'start_email_id');
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('fixed_at');
    }
}
