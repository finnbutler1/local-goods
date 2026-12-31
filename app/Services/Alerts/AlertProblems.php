<?php

namespace App\Services\Alerts;

use App\Enums\AlertKind;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AdminAuditEvent;
use App\Models\AlertProblem;
use App\Models\AlertSend;
use App\Models\AppError;
use App\Models\Merchant;
use App\Models\MoneyCheck;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\SolvencyCheckRun;
use App\Models\StripeEvent;
use App\Services\Audit\AuditLog;
use App\Services\Payments\OpenShortfalls;
use App\Support\DatabaseEncryption;
use App\Support\DatabaseRights;
use App\Support\StripeMode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Looks for urgent problems (ADR 0055) in what is already saved, and keeps one
 * open alert_problems row for each. Reads only its own tables and stored
 * results: never Stripe, never the AI, and it never writes to the ledger.
 *
 * A look that itself fails changes nothing about its problem: "couldn't look"
 * is never "fixed". The failure is in the summary.
 */
class AlertProblems
{
    /** @var list<string> kinds that could not be looked at in the last update() */
    public array $unread = [];

    public function __construct(private ServerHealth $server, private DatabaseRights $rights) {}

    public function update(): void
    {
        $this->unread = [];
        foreach ($this->looks() as $kind => $look) {
            try {
                /** @var array<string, array{place?: string, count?: int, since?: CarbonImmutable}> $found */
                $found = $look();
            } catch (Throwable $e) {
                report($e);
                $this->unread[] = $kind;

                continue;
            }
            $this->save(AlertKind::from($kind), $found);
        }
    }

    /** @return array<string, Closure(): array<string, array<string, mixed>>> kind => its open problems, by key */
    private function looks(): array
    {
        $one = fn (AlertKind $kind, bool $is, array $more = []) => $is ? [$kind->value => $more] : [];

        return [
            AlertKind::PaymentsBlocked->value => fn () => $one(AlertKind::PaymentsBlocked, StripeMode::blocked()),
            AlertKind::DailyCheckFailed->value => fn () => $one(AlertKind::DailyCheckFailed, MoneyCheck::latestFinished()?->status === MoneyCheck::STATUS_FAILED),
            AlertKind::DailyCheckMissing->value => fn () => $one(AlertKind::DailyCheckMissing, $this->dailyCheckMissing()),
            AlertKind::LedgerCheckFailed->value => fn () => $one(AlertKind::LedgerCheckFailed, $this->ledgerCheckFailed()),
            AlertKind::OpenShortfall->value => fn () => $one(AlertKind::OpenShortfall, ($n = count(OpenShortfalls::byChange())) > 0, ['count' => max(1, $n)]),
            AlertKind::MoneyNeedsAPerson->value => fn () => $this->moneyMessages(),
            AlertKind::ShopToConfirm->value => fn () => $this->shopsToConfirm(),
            AlertKind::WebhookFailing->value => fn () => $this->webhook(),
            AlertKind::StripeMessageStuck->value => fn () => $this->stuckMessages(),
            AlertKind::FraudCheckDown->value => fn () => $one(AlertKind::FraudCheckDown, $this->fraudCheckDown()),
            AlertKind::DatabaseNotEncrypted->value => fn () => $one(AlertKind::DatabaseNotEncrypted, DatabaseEncryption::isOff()),
            AlertKind::DatabaseLoginTooStrong->value => fn () => $one(AlertKind::DatabaseLoginTooStrong, $this->loginTooStrong()),
            AlertKind::DiskFull->value => fn () => $one(AlertKind::DiskFull, ($this->server->diskPercent() ?? 0) > (int) config('alerts.disk_percent')),
            AlertKind::MemoryFull->value => fn () => $one(AlertKind::MemoryFull, $this->memoryFull()),
            AlertKind::AppError->value => fn () => $this->repeatedErrors(),
            AlertKind::AdminTwoStepOff->value => fn () => $this->auditLines(AlertKind::AdminTwoStepOff, AuditAction::TwoStepOff),
            AlertKind::AdminNewRecoveryCodes->value => fn () => $this->auditLines(AlertKind::AdminNewRecoveryCodes, AuditAction::RecoveryCodesMade),
            AlertKind::AdminAdded->value => fn () => $this->auditLines(AlertKind::AdminAdded, AuditAction::PlatformAdminAdded) + $this->accessWithoutALine(),
        ];
    }

    /** Late by a good hour, so the minutes around today's run are no alarm, and never while the scheduler is still catching up after a gap. */
    private function dailyCheckMissing(): bool
    {
        $since = AlertState::get(AlertState::RUNNING_SINCE);

        return MoneyCheck::exists() && MoneyCheck::isOverdue()
            && ! MoneyCheck::whereIn('status', MoneyCheck::FINISHED_STATUSES)->where('finished_at', '>=', now()->subHours(MoneyCheck::OVERDUE_AFTER_HOURS + 1))->exists()
            && $since !== null && $since->lte(now()->subMinutes((int) config('alerts.daily_check_catch_up_minutes')));
    }

    /** A check after a Stripe event, a deploy or a button. The daily one has its own problem. */
    private function ledgerCheckFailed(): bool
    {
        $newest = SolvencyCheckRun::latest();

        return $newest !== null && ! $newest->passed && $newest->trigger !== SolvencyCheckRun::TRIGGER_DAILY;
    }

    /** Errors of this kind with no Daily Check started later that read everything and found nothing wrong. */
    private function sinceCleanCheck(string $kind): Collection
    {
        $passed = MoneyCheck::where('status', MoneyCheck::STATUS_PASSED)->where('fully_checked', true)->latest('started_at')->value('started_at');

        return AppError::where('kind', $kind)->when($passed, fn ($q) => $q->where('period_start', '>', $passed->subSeconds(ErrorCounts::PERIOD_SECONDS)))->get();
    }

    /** Open until a Daily Check that started later finds nothing wrong. */
    private function moneyMessages(): array
    {
        $rows = $this->sinceCleanCheck(AlertFile::MONEY);

        return $rows->isEmpty() ? [] : [AlertKind::MoneyNeedsAPerson->value => ['count' => (int) $rows->sum('count'), 'since' => $rows->min('period_start')->toImmutable()]];
    }

    /**
     * Starts with any message from Stripe that failed because of us, or three
     * wrong signatures in an hour with no good message in that hour. Ends once
     * a message is handled after the last failure.
     */
    private function webhook(): array
    {
        $key = AlertKind::WebhookFailing->value;
        $failures = fn () => AppError::where(fn ($q) => $q->where('kind', AlertFile::WEBHOOK)
            ->orWhere(fn ($q) => $q->where('kind', AlertFile::APP_ERROR)->where('route', AlertFile::WEBHOOK_ROUTE)));
        $good = StripeEvent::max('processed_at');
        $good = $good === null ? null : CarbonImmutable::parse($good, 'UTC');

        $open = AlertProblem::where('open_key', $key)->first();
        if ($open !== null) {
            $last = $failures()->max('period_start');
            // Counted per five minutes, so only a message after those five minutes surely came later.
            $over = $last === null || ($good !== null && $good->gte(CarbonImmutable::parse($last, 'UTC')->addSeconds(ErrorCounts::PERIOD_SECONDS)));

            return $over ? [] : [$key => ['count' => max(1, (int) $failures()->where('period_start', '>=', $open->first_seen_at)->sum('count'))]];
        }

        $before = AlertProblem::where('kind', AlertKind::WebhookFailing)->max('fixed_at');
        $ours = $failures()->where('place', '!=', AlertFile::WRONG_SIGNATURE)->where('period_start', '>=', now()->subDay())
            ->when($before, fn ($q) => $q->where('period_start', '>', $before))->get();
        $unsigned = $good !== null && $good->gte(now()->subHour()) ? collect()
            : $failures()->where('place', AlertFile::WRONG_SIGNATURE)->where('period_start', '>=', now()->subHour())->get();
        $rows = $unsigned->sum('count') >= 3 ? $ours->concat($unsigned) : $ours;

        return $rows->isEmpty() ? [] : [$key => ['count' => (int) $rows->sum('count'), 'since' => $rows->min('period_start')->toImmutable()]];
    }

    /** One problem for each message from Stripe that clashed (ADR 0057), open until that same message is recorded or a later Daily Check is clean. */
    private function stuckMessages(): array
    {
        $rows = $this->sinceCleanCheck(AlertFile::CLASH);
        if ($rows->isEmpty()) {
            return [];
        }
        $recorded = StripeEvent::where('processed_at', '>=', $rows->min('period_start'))->pluck('stripe_event_id')
            ->mapWithKeys(fn (string $id) => [AlertFile::stripeMessage($id) => true]);

        return $rows->groupBy('place')->reject(fn ($same, string $place) => $recorded->has($place))
            ->mapWithKeys(fn ($same, string $place) => [AlertKind::StripeMessageStuck->value.':'.$place => [
                'place' => $place, 'count' => (int) $same->sum('count'), 'since' => $same->min('period_start')->toImmutable(),
            ]])->all();
    }

    /** One for each shop, and a new one when the same shop waits again (ADR 0058). By number, never by name. */
    private function shopsToConfirm(): array
    {
        return Merchant::whereNotNull('confirmation_needed_at')->orderBy('id')->get(['id', 'confirmation_needed_at'])
            ->mapWithKeys(fn (Merchant $m) => [AlertKind::ShopToConfirm->value.':'.$m->id.':'.$m->confirmation_needed_at->getTimestamp() => [
                'place' => 'Shop Checks, shop number '.$m->id, 'since' => $m->confirmation_needed_at->toImmutable(),
            ]])->all();
    }

    private function fraudCheckDown(): bool
    {
        $last = Redemption::where('scored_by', '!=', 'seed')->latest('id')->limit(3)->pluck('scored_by');

        return $last->count() === 3 && $last->every(fn ($by) => $by === 'fallback')
            // Once down, it is down until a check finishes.
            || ($last->first() === 'fallback' && AlertProblem::where('open_key', AlertKind::FraudCheckDown->value)->exists());
    }

    /** Only once the app has run on the limited login (ADR 0064): going back to a stronger one is never quiet. */
    private function loginTooStrong(): bool
    {
        $changes = $this->rights->tableChanges();
        $limitedBefore = AlertState::get(AlertState::LIMITED_LOGIN_SINCE) !== null;
        if ($changes === [] && ! $limitedBefore) {
            AlertState::set(AlertState::LIMITED_LOGIN_SINCE, CarbonImmutable::now());
        }

        return $limitedBefore && $changes !== null && $changes !== [];
    }

    private function memoryFull(): bool
    {
        if (($this->server->memoryPercent() ?? 0) <= (int) config('alerts.memory_percent')) {
            AlertState::set(AlertState::MEMORY_HIGH_SINCE, null);

            return false;
        }
        $since = AlertState::get(AlertState::MEMORY_HIGH_SINCE);
        if ($since === null) {
            AlertState::set(AlertState::MEMORY_HIGH_SINCE, CarbonImmutable::now());

            return false;
        }

        return $since->lte(now()->subMinutes((int) config('alerts.memory_minutes')));
    }

    /** The webhook's own errors have their own problem. An open one stays open while the error still happens at all. */
    private function repeatedErrors(): array
    {
        $rows = AppError::where('kind', AlertFile::APP_ERROR)->where(fn ($q) => $q->whereNull('route')->orWhere('route', '!=', AlertFile::WEBHOOK_ROUTE))
            ->where('period_start', '>=', now()->subMinutes((int) config('alerts.repeated_error_minutes')))->get();
        $open = AlertProblem::open()->where('kind', AlertKind::AppError)->pluck('open_key')->all();

        return $rows->groupBy('fingerprint')->mapWithKeys(fn ($same, $print) => ['app_error:'.$print => [
            'count' => (int) $same->sum('count'),
            'place' => mb_strcut($same->first()->place.($same->first()->route === null ? '' : ', page '.$same->first()->route), 0, 191),
        ]])->filter(fn ($found, $key) => $found['count'] >= (int) config('alerts.repeated_error_count') || in_array($key, $open, true))->all();
    }

    /**
     * Lines of the audit log about a platform admin (ADR 0056), one problem each.
     * Shown for a day, and longer if its email has not gone out yet.
     */
    private function auditLines(AlertKind $kind, AuditAction $action): array
    {
        $lines = AuditLog::linesSince($action, now()->subDays(30))
            ->filter(fn (AdminAuditEvent $e) => $action === AuditAction::PlatformAdminAdded || ($e->details['platform_admin'] ?? false) === true);
        if ($lines->isEmpty()) {
            return [];
        }
        $known = AlertProblem::where('kind', $kind)->with('startEmail')->get()->keyBy('place');

        return $lines->filter(function (AdminAuditEvent $e) use ($known) {
            $problem = $known->get(self::auditPlace($e));

            return $problem === null || ($problem->fixed_at === null && self::stillShown($problem));
        })->mapWithKeys(fn (AdminAuditEvent $e) => ['audit:'.$e->id => ['place' => self::auditPlace($e), 'since' => $e->occurred_at]])->all();
    }

    /** For a day, and until its email is out. */
    private static function stillShown(AlertProblem $problem): bool
    {
        return $problem->first_seen_at->gt(now()->subDay()) || $problem->startEmail?->status !== AlertSend::SENT;
    }

    /**
     * Platform admin access that appeared in the access table with no line in
     * the audit log: not given by the app. The access that is there at the
     * first look counts as known.
     */
    private function accessWithoutALine(): array
    {
        $all = OrganizationMembership::where('role', Role::PlatformAdmin)->with('user')->orderBy('id')->get();
        if (AlertState::get(AlertState::ADMINS_KNOWN) === null) {
            $all->filter->isActive()->each(fn ($m) => AlertState::set(AlertState::ADMIN.$m->id, CarbonImmutable::now()));
            AlertState::set(AlertState::ADMINS_KNOWN, CarbonImmutable::now());

            return [];
        }

        $found = [];
        foreach ($all as $m) {
            $name = AlertState::ADMIN.$m->id;
            $known = AlertState::get($name) !== null;
            if (! $m->isActive() || $known) {
                if (! $m->isActive() && $known) {
                    AlertState::set($name, null);   // given back later, it is new again
                }

                continue;
            }
            $key = 'access:'.$m->id;
            $open = AlertProblem::where('open_key', $key)->with('startEmail')->first();
            $told = AuditLog::hasSince(AuditAction::PlatformAdminAdded, $m->user, AlertState::changedAt($name));
            if ($open === null ? $told : ! self::stillShown($open)) {
                AlertState::set($name, CarbonImmutable::now());

                continue;
            }
            $found[$key] = ['place' => 'Accounts, account number '.$m->user_id.', with no line in the Audit Log'];
        }

        return $found;
    }

    private static function auditPlace(AdminAuditEvent $e): string
    {
        return 'Audit Log line '.$e->id;
    }

    /** @param  array<string, array{place?: string, count?: int, since?: CarbonImmutable}>  $found */
    private function save(AlertKind $kind, array $found): void
    {
        $now = CarbonImmutable::now()->startOfSecond();
        foreach ($found as $key => $what) {
            // The unique key makes a second run at the same moment update, never add.
            AlertProblem::insertOrIgnore([['kind' => $kind->value, 'open_key' => $key, 'level' => AlertProblem::URGENT, 'place' => $what['place'] ?? null, 'count' => $what['count'] ?? 1,
                'first_seen_at' => $what['since'] ?? $now, 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now]]);
            AlertProblem::where('open_key', $key)->update(['last_seen_at' => $now, 'clear_since' => null] + (isset($what['count']) ? ['count' => $what['count']] : []));
        }

        AlertProblem::open()->where('kind', $kind)->whereNotIn('open_key', array_keys($found))->whereNull('clear_since')->update(['clear_since' => $now]);
        AlertProblem::open()->where('kind', $kind)->where('clear_since', '<=', $now->subMinutes((int) config('alerts.fixed_after_minutes')))->update(['fixed_at' => $now, 'open_key' => null]);
    }
}
