<?php

namespace App\Support;

use App\Models\User;
use App\Services\Sandbox\Sandbox;
use Illuminate\Contracts\Session\Session;

/**
 * Staff are signed out after 30 minutes without activity, and 12 hours after
 * signing in however active they are (ADR 0056). Both times are kept in the
 * session itself. Shared demo staff logins follow the same times; employees,
 * merchants, judges and sandboxes are not touched.
 */
class StaffTimeout
{
    public const SIGNED_IN = 'staff_signed_in_at';

    public const ACTIVE = 'staff_active_at';

    public const IDLE = 'idle';

    public const MAX = 'max';

    public function __construct(private RequiredTwoStep $twoStep, private CurrentOrganization $current) {}

    public function appliesTo(?User $user): bool
    {
        return $user !== null && ! Sandbox::active() && $this->twoStep->hasStaffAccess($user);
    }

    public static function start(Session $session): void
    {
        $session->put([self::SIGNED_IN => now()->getTimestamp(), self::ACTIVE => now()->getTimestamp()]);
    }

    /** A session from before this rule starts its times on its first request. */
    public static function startIfNew(Session $session): void
    {
        if (! is_int($session->get(self::SIGNED_IN)) || ! is_int($session->get(self::ACTIVE))) {
            self::start($session);
        }
    }

    public static function touch(Session $session): void
    {
        $session->put(self::ACTIVE, now()->getTimestamp());
    }

    /** Which limit this session has passed, or null. */
    public static function endedBy(Session $session): ?string
    {
        $left = self::left($session);

        return $left['max'] <= 0 ? self::MAX : ($left['idle'] <= 0 ? self::IDLE : null);
    }

    /** @return array{idle: int, max: int} seconds left of each */
    public static function left(Session $session): array
    {
        $now = now()->getTimestamp();

        return [
            'idle' => (int) $session->get(self::ACTIVE) + 60 * (int) config('staff_session.idle_minutes') - $now,
            'max' => (int) $session->get(self::SIGNED_IN) + 3600 * (int) config('staff_session.max_hours') - $now,
        ];
    }

    public static function message(string $endedBy): string
    {
        return $endedBy === self::MAX
            ? 'You were logged out because it has been '.config('staff_session.max_hours').' hours since you logged in. Log in again to carry on.'
            : 'You were logged out after '.config('staff_session.idle_minutes').' minutes without activity, to keep the account safe. Log in again to carry on.';
    }

    /** The account and the organization it acts for now, as a code: a covered page opens again only for the same two. */
    public function who(User $user): string
    {
        return substr(hash_hmac('sha256', 'staff-page|'.$user->id.'|'.$this->current->current($user)?->id, (string) config('app.key')), 0, 32);
    }
}
