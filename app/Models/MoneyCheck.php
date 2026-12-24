<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

/**
 * The daily money check (ADR 0051), one row per day in DC. "failed" means it
 * ran and found a problem; "error" means it couldn't finish. A day whose
 * check errored, or has said "running" for STUCK_AFTER_MINUTES (it crashed),
 * can be started again the same day; one that finished can't. Each start is a
 * numbered attempt, and only the newest attempt may save its result.
 */
class MoneyCheck extends Model
{
    /** Nothing has run yet: noted by the first deploy, so the first warning comes 24 hours after it, not at once. */
    public const STATUS_EXPECTED = 'expected';

    public const STATUS_RUNNING = 'running';

    public const STATUS_PASSED = 'passed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_ERROR = 'error';

    public const FINISHED_STATUSES = [self::STATUS_PASSED, self::STATUS_FAILED];

    /** After this long, "running" means it crashed. */
    public const STUCK_AFTER_MINUTES = 30;

    /** With no finished check for this long, platform admins are warned. */
    public const OVERDUE_AFTER_HOURS = 24;

    protected $fillable = [
        'ran_on', 'status', 'attempts', 'fully_checked', 'solvency_check_id', 'mismatch_count', 'mismatches', 'open_shortfall_cents',
        'error', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return ['fully_checked' => 'boolean', 'mismatches' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    /** The first deploy only: from now on a daily check is expected. False when there is already any row. */
    public static function expectFromNow(): bool
    {
        if (self::exists()) {
            return false;
        }

        return self::insertOrIgnore(['ran_on' => now('America/New_York')->toDateString(), 'status' => self::STATUS_EXPECTED, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]) === 1;
    }

    /** Claims today's check, or null when it has finished or is running now. Two servers can't both get it. */
    public static function start(): ?self
    {
        $today = now('America/New_York')->toDateString();

        try {
            return self::create(['ran_on' => $today, 'status' => self::STATUS_RUNNING, 'attempts' => 1, 'started_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            $check = self::where('ran_on', $today)->sole();
        }

        if ($check->isFinished() || $check->isRunning()) {
            return null;
        }

        // The attempt number we read is the claim: whoever moves it on first has it.
        $claimed = self::whereKey($check->id)->where('attempts', $check->attempts)->where('status', $check->status)->update([
            'status' => self::STATUS_RUNNING,
            'attempts' => $check->attempts + 1,
            'started_at' => now(),
            'error' => $check->isStuck() ? 'Attempt '.$check->attempts.' stopped without finishing.' : $check->error,
        ]);

        return $claimed === 1 ? $check->refresh() : null;
    }

    /**
     * Saves this attempt's result. False (nothing written) if a newer attempt
     * has taken over. "error" keeps why the last attempt failed, even after a later one finishes.
     *
     * @param  list<string>  $mismatches
     */
    public function finish(string $status, bool $fullyChecked, array $mismatches = [], int $openShortfallCents = 0, ?int $solvencyCheckId = null): bool
    {
        if (! in_array($status, self::FINISHED_STATUSES, true)) {
            throw new InvalidArgumentException('A check finishes as passed or failed.');
        }

        return $this->saveAttempt([
            'status' => $status,
            'fully_checked' => $fullyChecked,
            'mismatch_count' => count($mismatches),
            'mismatches' => $mismatches === [] ? null : $mismatches,
            'open_shortfall_cents' => $openShortfallCents,
            'solvency_check_id' => $solvencyCheckId,
            'finished_at' => now(),
        ]);
    }

    /** This attempt couldn't finish; today's check can be started again. */
    public function fail(string $error): bool
    {
        return $this->saveAttempt(['status' => self::STATUS_ERROR, 'error' => $error]);
    }

    /** No check has finished in the last 24 hours, none is running now, and the first wasn't only just expected. */
    public static function isOverdue(): bool
    {
        return ! self::whereIn('status', self::FINISHED_STATUSES)->where('finished_at', '>=', now()->subHours(self::OVERDUE_AFTER_HOURS))->exists()
            && ! self::running()->exists()
            && ! self::startedRecently();
    }

    /** The very first row (the first deploy's note, or the first check) is less than 24 hours old, so 24 hours without a result can't have passed. */
    private static function startedRecently(): bool
    {
        $first = self::oldest('id')->first();

        return $first !== null && $first->created_at->greaterThanOrEqualTo(now()->subHours(self::OVERDUE_AFTER_HOURS));
    }

    /** The newest result, whatever it was; null before the first one. */
    public static function latestFinished(): ?self
    {
        return self::whereIn('status', self::FINISHED_STATUSES)->latest('finished_at')->latest('id')->first();
    }

    public function scopeRunning(Builder $query): void
    {
        $query->where('status', self::STATUS_RUNNING)->where('started_at', '>', now()->subMinutes(self::STUCK_AFTER_MINUTES));
    }

    public function isFinished(): bool
    {
        return in_array($this->status, self::FINISHED_STATUSES, true);
    }

    public function isRunning(): bool
    {
        return $this->status === self::STATUS_RUNNING && ! $this->isStuck();
    }

    public function isStuck(): bool
    {
        return $this->status === self::STATUS_RUNNING && $this->started_at->lessThanOrEqualTo(now()->subMinutes(self::STUCK_AFTER_MINUTES));
    }

    public function solvencyCheck(): BelongsTo
    {
        return $this->belongsTo(SolvencyCheckRun::class, 'solvency_check_id');
    }

    /** @param  array<string, mixed>  $values */
    private function saveAttempt(array $values): bool
    {
        $current = self::whereKey($this->id)->where('attempts', $this->attempts)->where('status', self::STATUS_RUNNING)->first();
        if ($current === null) {
            return false;
        }

        // Checked again in the update itself, in case a newer attempt starts in between.
        $saved = self::whereKey($this->id)->where('attempts', $this->attempts)->where('status', self::STATUS_RUNNING)
            ->update($current->fill($values)->getDirty()) === 1;
        $this->refresh();

        return $saved;
    }
}
