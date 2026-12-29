<?php

namespace App\Services\Applications;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\EmployerApplication;
use App\Models\MerchantApplication;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * The parts of a joining pipeline that don't care what is joining (ADR
 * 0047 step 8, lifted from MerchantApplications, ADR 0031): each move is
 * one UPDATE that only succeeds from the expected status, plus one
 * append-only event (who, when, why), in one transaction, so no step is
 * skipped and two presses can't both win. Status links carry a token after
 * the #; only its SHA-256 is stored.
 *
 * A class using this defines MOVED_ON (the message for a move that lost)
 * and says which models and foreign key it works on.
 */
trait ApplicationPipeline
{
    /** @return class-string<Model> */
    abstract protected static function applicationClass(): string;

    /** @return class-string<Model> */
    abstract protected static function eventClass(): string;

    /** The events table's column pointing at the application. */
    abstract protected static function eventForeignKey(): string;

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** The application a "<id>.<token>" key opens, or null. Same answer for every kind of miss. */
    protected static function findByKey(string $key): ?Model
    {
        if (! preg_match('/^(\d{1,12})\.([A-Za-z0-9]{40})$/', trim($key), $m)) {
            return null;
        }

        $application = static::applicationClass()::find((int) $m[1]);

        return $application && hash_equals($application->status_token_hash, self::hashToken($m[2])) ? $application : null;
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  array<string, mixed>  $logged  more columns of the event
     */
    private function move(Model $application, string $from, string $to, string $actor, ?User $by, string $reason, array $columns = [], array $logged = []): Model
    {
        return DB::transaction(function () use ($application, $from, $to, $actor, $by, $reason, $columns, $logged) {
            $this->claim($application, $from, $to, $columns);
            $this->log($application, $from, $to, $actor, $by, $reason, $logged);

            return $application->fresh();
        });
    }

    /** @param  array<string, mixed>  $columns */
    private function claim(Model $application, string $from, string $to, array $columns = []): void
    {
        $moved = static::applicationClass()::whereKey($application->getKey())->where('status', $from)
            ->update(['status' => $to, 'updated_at' => now(), ...$columns]);
        if ($moved !== 1) {
            throw new InvalidArgumentException(static::MOVED_ON);
        }
    }

    /** @param  array<string, mixed>  $more */
    private function log(Model $application, ?string $from, string $to, string $actor, ?User $by, string $reason, array $more = []): void
    {
        static::eventClass()::create([
            static::eventForeignKey() => $application->getKey(), 'from_status' => $from, 'to_status' => $to,
            'actor' => $actor, 'actor_user_id' => $by?->id, 'reason' => $reason, ...$more,
        ]);
        // A person's yes or no goes in the audit log too (ADR 0056); the reason stays in the row above.
        $decision = $by === null ? null : match ($to) {
            MerchantApplication::BID_APPROVED, EmployerApplication::APPROVED => AuditAction::ApplicationApproved,
            MerchantApplication::DECLINED, EmployerApplication::DECLINED => AuditAction::ApplicationDeclined,
            default => null,
        };
        if ($decision !== null) {
            AuditLog::record($decision, $by, $application);
        }
    }

    /** The same person deciding the same again, word for word: a form sent twice (ADR 0052), not a second decision. */
    public static function isRepeat(Model $application, string $to, User $by, string $reason): bool
    {
        return static::eventClass()::where(static::eventForeignKey(), $application->getKey())
            ->where('to_status', $to)->where('actor_user_id', $by->id)->where('reason', trim($reason))->exists();
    }

    private function ensureStaff(User $by): void
    {
        if (! $by->hasRole(Role::BidAdmin, Role::PlatformAdmin)) {
            throw new LogicException('Only a BID admin or the platform admin decides on applications.');
        }
    }

    private function reason(string $reason): string
    {
        if (mb_strlen($reason = trim($reason)) < 5) {
            throw new InvalidArgumentException('Write a reason (at least 5 characters). The applicant sees it.');
        }

        return $reason;
    }
}
