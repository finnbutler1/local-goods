<?php

namespace App\Services\Audit;

use App\Enums\AuditAction;
use App\Models\AdminAuditEvent;
use App\Models\Correction;
use App\Models\CreditPurchase;
use App\Models\District;
use App\Models\Employer;
use App\Models\Invitation;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Sandbox\Sandbox;
use App\Services\Solvency\SolvencyGuard;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * The only writer of the admin audit log (ADR 0056).
 *
 * - Money, settings and access: called last inside the transaction that makes
 *   the change. If the line can't be saved, nothing is.
 * - Passwords, two-step and sign-ins: a line that can't be saved is reported,
 *   and the person carries on. The log can never lock anyone out.
 * - Nothing is written inside a sandbox: its people and money are pretend.
 * - Details are checked against the action's own list. Never an email, name,
 *   code, link, Stripe id, IP address or typed text. A reason stays in the
 *   decision's own record, which the line points at.
 */
class AuditLog
{
    /** A short code word (a role, a kind, a date): no spaces, @, # or slashes, so no text, address or link fits. */
    private const WORD = '/^[a-z0-9][a-z0-9_-]{0,31}$/';

    private static bool $deploying = false;

    /**
     * @param  User|string  $by  who did it, or AdminAuditEvent::COMMAND, DEPLOY or VISITOR
     * @param  array<string, int|bool|string|null>  $details
     */
    public static function record(AuditAction $action, User|string $by, ?Model $about = null, array $details = [], ?int $districtId = null): void
    {
        // The demo seed's made-up history is nobody's action, but a platform admin is always written down.
        if (Sandbox::active() || ($action !== AuditAction::PlatformAdminAdded && app(SolvencyGuard::class)->isSeeding())) {
            return;
        }
        $line = self::line($action, $by, $about, $details, $districtId);   // a mistake in our own code shows in tests, whatever the action
        if (! $action->mustBeSaved()) {
            try {
                AdminAuditEvent::create($line);
            } catch (Throwable $e) {
                report($e);
            }

            return;
        }
        if (! app()->isProduction() && app('db.transactions')->callbackApplicableTransactions()->isEmpty()) {
            throw new LogicException("{$action->value} must be recorded in the same transaction as the change.");
        }
        AdminAuditEvent::create($line);
    }

    /** Whether this account already has such a line from the last few minutes. */
    public static function hasRecent(AuditAction $action, Model $about, int $minutes): bool
    {
        return self::hasSince($action, $about, now()->subMinutes($minutes));
    }

    public static function hasSince(AuditAction $action, Model $about, ?CarbonInterface $since): bool
    {
        return AdminAuditEvent::where('action', $action)->when($since, fn ($q) => $q->where('occurred_at', '>=', $since))
            ->where('subject_type', Str::snake(class_basename($about)))->where('subject_id', $about->getKey())->exists();
    }

    /** @return Collection<int, AdminAuditEvent> to read only, oldest first */
    public static function linesSince(AuditAction $action, CarbonInterface $since): Collection
    {
        return AdminAuditEvent::where('action', $action)->where('occurred_at', '>=', $since)->orderBy('id')->get();
    }

    /** For code a page and a command share: the person signed in, or else the deploy or a command. */
    public static function whoeverIsHere(): User|string
    {
        return Auth::user() ?? (self::$deploying ? AdminAuditEvent::DEPLOY : AdminAuditEvent::COMMAND);
    }

    /** demo:seed-accounts, the deploy's own step, runs in here. */
    public static function duringDeploy(callable $work): mixed
    {
        self::$deploying = true;
        try {
            return $work();
        } finally {
            self::$deploying = false;
        }
    }

    /** A file is about to be sent (RecordDownload). If the line can't be saved, the file isn't sent. */
    public static function download(User $by, string $report, ?Model $about): void
    {
        if (! Sandbox::active()) {
            AdminAuditEvent::create(self::line(AuditAction::Downloaded, $by, $about, ['report' => $report], null));
        }
    }

    /** @return array<string, mixed> */
    private static function line(AuditAction $action, User|string $by, ?Model $about, array $details, ?int $districtId): array
    {
        if (is_string($by) && ! in_array($by, [AdminAuditEvent::COMMAND, AdminAuditEvent::DEPLOY, AdminAuditEvent::VISITOR], true)) {
            throw new LogicException('Say who did it: a login, a command or the deploy.');
        }
        self::check($action, $details);

        return [
            'occurred_at' => now(),
            'action' => $action,
            'actor_kind' => is_string($by) ? $by : AdminAuditEvent::PERSON,
            'actor_user_id' => is_string($by) ? null : $by->id,
            // Signing in or out has no organization chosen yet, so the login's own account type.
            'actor_role' => is_string($by) ? null : ($by->actingRole() ?? $by->accountType()),
            'subject_type' => $about === null ? null : Str::snake(class_basename($about)),
            'subject_id' => $about?->getKey(),
            'district_id' => $districtId ?? ($about === null ? null : self::districtOf($about)),
            'details' => $details === [] ? null : $details,
        ];
    }

    private static function check(AuditAction $action, array $details): void
    {
        if (($extra = array_diff(array_keys($details), $action->fields())) !== []) {
            throw new LogicException("The audit log doesn't take these details for {$action->value}: ".implode(', ', $extra));
        }
        foreach ($details as $name => $value) {
            if (! ($value === null || is_int($value) || is_bool($value) || (is_string($value) && preg_match(self::WORD, $value) === 1))) {
                throw new LogicException("The audit log takes only numbers, yes or no, dates and code words ({$action->value}, {$name}).");
            }
        }
    }

    private static function districtOf(Model $about): ?int
    {
        $id = match (true) {
            $about instanceof District => $about->id,
            $about instanceof Redemption, $about instanceof MerchantPayout => $about->merchant?->district_id,
            $about instanceof CreditPurchase => Employer::whereKey($about->employer_id)->value('district_id'),
            $about instanceof Correction => $about->merchant_id !== null
                ? Merchant::whereKey($about->merchant_id)->value('district_id') : Employer::whereKey($about->employer_id)->value('district_id'),
            $about instanceof Invitation, $about instanceof OrganizationMembership => match ($about->organization_type) {
                OrganizationMembership::TYPE_DISTRICT => $about->organization_id,
                OrganizationMembership::TYPE_EMPLOYER => Employer::whereKey($about->organization_id)->value('district_id'),
                OrganizationMembership::TYPE_MERCHANT => Merchant::whereKey($about->organization_id)->value('district_id'),
                default => null,
            },
            default => $about->getAttributes()['district_id'] ?? null,
        };

        return $id === null ? null : (int) $id;
    }
}
