<?php

namespace App\Http\Controllers;

use App\Models\AlertSend;
use App\Services\Alerts\AlertSender;
use App\Services\Alerts\AlertState;
use App\Services\Alerts\ServerHealth;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/**
 * GET /health (ADR 0055): three short lines for an outside uptime check, which
 * looks for "site ok", "scheduler ok" and "alert email ok". Says nothing else:
 * no reason, time or count. Outside the web group, so no session, cookie or user.
 *
 * With the database down it still answers, 503, within a few seconds: it uses
 * a connection of its own that gives up quickly. /up stays as it is, for
 * Beanstalk: a database problem must not make Beanstalk replace the server.
 */
class HealthController extends Controller
{
    public const CONNECTION = 'health';

    private const SECONDS = 2;

    public function __invoke(ServerHealth $server): Response
    {
        $was = config('database.default');
        $readTimeout = ini_get('mysqlnd.net_read_timeout');

        try {
            $this->useQuickConnection($was);
            DB::connection()->getPdo();   // first, on its own: no answer here and no query is tried after it
            $late = $this->schedulerLate($server);
            $email = $this->alertEmail();
            [$status, $lines] = [200, ['site ok', 'scheduler '.($late ? 'late' : 'ok'), 'alert email '.$email]];
        } catch (Throwable) {
            // Not reported: this runs every few minutes, and the failing check is the alert.
            [$status, $lines] = [503, ['site problem', 'scheduler unknown', 'alert email unknown']];
        } finally {
            DB::setDefaultConnection($was);
            if ($was !== self::CONNECTION && config('database.connections.'.self::CONNECTION) !== null) {
                DB::purge(self::CONNECTION);
            }
            if ($readTimeout !== false) {
                ini_set('mysqlnd.net_read_timeout', $readTimeout);
            }
        }

        return response(implode("\n", $lines)."\n", $status, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }

    /** MySQL only: a file can't hang, and a test's in-memory database has just one connection. */
    private function useQuickConnection(string $default): void
    {
        $settings = config('database.connections.'.$default);
        if (($settings['driver'] ?? null) !== 'mysql') {
            return;
        }
        // The first limits connecting, the second waiting for an answer.
        ini_set('mysqlnd.net_read_timeout', (string) self::SECONDS);
        config(['database.connections.'.self::CONNECTION => ['options' => [PDO::ATTR_TIMEOUT => self::SECONDS] + ($settings['options'] ?? [])] + $settings]);
        DB::setDefaultConnection(self::CONNECTION);
    }

    /** Late after 15 minutes. A new deploy, or a server that has only just started, gets as long to begin. */
    private function schedulerLate(ServerHealth $server): bool
    {
        $limit = CarbonImmutable::now()->subMinutes((int) config('alerts.scheduler_late_minutes'));
        $fresh = fn (string $name) => AlertState::get($name)?->gte($limit) ?? false;
        $up = $server->uptimeSeconds();

        return ! $fresh(AlertState::LAST_RUN) && ! $fresh(AlertState::DEPLOYED)
            && ($up === null || $up > 60 * (int) config('alerts.scheduler_late_minutes'));
    }

    /** "ok" only when the last alert email really went. Anything else counts as a problem outside: a lost setting would otherwise be silence. */
    private function alertEmail(): string
    {
        $last = AlertSend::where('status', '!=', AlertSend::SENDING)->latest('attempted_at')->latest('id')->value('status');

        return match (true) {
            ! AlertSender::on() => 'off',
            $last === null => 'not sent yet',
            $last === AlertSend::SENT => 'ok',
            default => 'problem',
        };
    }
}
