<?php

namespace App\Services\Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** A few times alerts must remember between runs (ADR 0055), in alert_state. */
class AlertState
{
    /** When alerts:check last ran: how /health knows the scheduler is alive. */
    public const LAST_RUN = 'last_run';

    /** Since when it has run without a gap. Starts again after a deploy, restart or outage longer than scheduler_late_minutes. */
    public const RUNNING_SINCE = 'running_since';

    /** When the newest deploy or settings change started. */
    public const DEPLOYED = 'deployed';

    /** The app has run on a database login that can't change tables (ADR 0064). */
    public const LIMITED_LOGIN_SINCE = 'limited_login_since';

    public const MEMORY_HIGH_SINCE = 'memory_high_since';

    /** Set once the platform admins there were at the first look are known (ADR 0056). */
    public const ADMINS_KNOWN = 'admins_known';

    /** With an access row's number: known since, or empty once it was seen removed. */
    public const ADMIN = 'admin_access:';

    public static function changedAt(string $name): ?CarbonImmutable
    {
        $at = DB::table('alert_state')->where('name', $name)->value('updated_at');

        return $at === null ? null : CarbonImmutable::parse($at, 'UTC');
    }

    public static function get(string $name): ?CarbonImmutable
    {
        $at = DB::table('alert_state')->where('name', $name)->value('at');

        return $at === null ? null : CarbonImmutable::parse($at, 'UTC');
    }

    public static function set(string $name, ?CarbonImmutable $at): void
    {
        DB::table('alert_state')->upsert([['name' => $name, 'at' => $at?->utc()->format('Y-m-d H:i:s'), 'created_at' => now(), 'updated_at' => now()]], ['name'], ['at', 'updated_at']);
    }

    /** Called at the start of every run. */
    public static function ran(): void
    {
        $now = CarbonImmutable::now();
        $last = self::get(self::LAST_RUN);
        if ($last === null || $last->lt($now->subMinutes((int) config('alerts.scheduler_late_minutes'))) || self::get(self::RUNNING_SINCE) === null) {
            self::set(self::RUNNING_SINCE, $now);
        }
        self::set(self::LAST_RUN, $now);
    }
}
