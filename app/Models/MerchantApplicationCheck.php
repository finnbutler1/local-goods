<?php

namespace App\Models;

use App\Services\Districts\Checks\ApplicationChecks;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One automatic check of a merchant application, one time it ran (ADR 0058). Append-only; only ApplicationChecks writes one, and the newest counts. */
class MerchantApplicationCheck extends Model
{
    public $timestamps = false;

    protected $fillable = ['merchant_application_id', 'name', 'result', 'reason', 'checked_at'];

    protected function casts(): array
    {
        return ['checked_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A check result is never edited: run the checks again.'));
        static::deleting(fn () => throw new LogicException('A check result is never deleted on its own.'));
    }

    public function label(): string
    {
        return ApplicationChecks::LINES[$this->name];
    }

    public function resultLabel(): string
    {
        return ApplicationChecks::RESULTS[$this->result];
    }

    public function passed(): bool
    {
        return $this->result === ApplicationChecks::PASSED;
    }

    /** What it found, in plain words. */
    public function sentence(): string
    {
        return ApplicationChecks::sentence($this->name, $this->reason);
    }

    /** Approving with this line open needs a written explanation. Not when there was nothing to check it with, or another line says why. */
    public function needsExplanation(): bool
    {
        return ! $this->passed() && ! in_array($this->reason, ApplicationChecks::NOTHING_TO_EXPLAIN, true);
    }
}
