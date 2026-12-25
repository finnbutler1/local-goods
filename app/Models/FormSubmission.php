<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One form that was sent, found by its one-time key (ADR 0052). "working"
 * until the record it makes is saved, then "done" with that record's id.
 * App\Services\Forms\FormSubmissions is the only place that changes one.
 */
class FormSubmission extends Model
{
    public const WORKING = 'working';

    public const DONE = 'done';

    /**
     * After this long a first attempt counts as dead. Longer than the slowest
     * fraud check (two tries of 20 seconds). If it is only slow, it can't
     * save any more: FormAttempt::finish() refuses it.
     */
    public const DEAD_AFTER_SECONDS = 120;

    protected $fillable = ['key_hash', 'owner', 'action', 'fingerprint', 'status', 'attempt', 'result', 'claimed_at'];

    protected function casts(): array
    {
        return ['result' => 'array', 'claimed_at' => 'datetime', 'attempt' => 'integer'];
    }

    public function isDone(): bool
    {
        return $this->status === self::DONE;
    }

    public function looksDead(): bool
    {
        return ! $this->isDone() && $this->claimed_at->lte(now()->subSeconds(self::DEAD_AFTER_SECONDS));
    }
}
