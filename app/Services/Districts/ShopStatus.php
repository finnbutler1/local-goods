<?php

namespace App\Services\Districts;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Merchant;
use App\Models\MerchantStatusChange as Change;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\PayCodes;
use App\Services\Payments\MerchantPayouts;
use App\Support\DemoLogins;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LogicException;

/**
 * Suspending, reopening and closing a shop, and pausing its payouts (ADR
 * 0058). The only writer of merchants.suspended_at, payouts_paused_at and
 * left_at.
 *
 * Suspended or closed: no new sale and no pay code, at once. A sale being
 * checked at that moment is refused when it would be saved
 * (RedemptionService reads the shop again, locked). Nothing here writes to
 * the ledger: what the shop is owed stays owed and is still paid, and held
 * payments are still decided. Only payouts_paused_at holds money back, and
 * then it stays owed (payoutHold, read right before each transfer).
 */
class ShopStatus
{
    public const NOT_OPEN = 'This shop isn\'t live, so there is nothing to suspend.';

    public const ALREADY_SUSPENDED = 'This shop is already suspended. Nothing changed.';

    public const NOT_SUSPENDED = 'This shop isn\'t suspended. Nothing changed.';

    public const ALREADY_PAUSED = 'Payouts to this shop are already paused. Nothing changed.';

    public const NOT_PAUSED = 'Payouts to this shop aren\'t paused. Nothing changed.';

    public const CLOSED = 'This shop is closed, and a closed shop can\'t be opened again. If it comes back, it applies as a new shop.';

    public const NEVER_JOINED = 'This shop was never approved, so there is nothing to close.';

    public const SHARED_LOGIN = 'Not available on the shared demo account. You can suspend a shop in Try it yourself.';

    /** On a payout that waits. The shop may read it. */
    public const PAYOUT_WAITS = 'Local Goods has paused payouts to this shop, so nothing was sent. The money is still owed.';

    public function __construct(private MerchantPayouts $payouts) {}

    public function suspend(Merchant $merchant, User $by, string $reason): void
    {
        $this->change($merchant, $by, $reason, Change::SUSPENDED, AuditAction::ShopSuspended, function (Merchant $locked) {
            match (true) {
                $locked->left_at !== null => throw new InvalidArgumentException(self::CLOSED),
                ! $locked->isApprovedAndLive() => throw new InvalidArgumentException(self::NOT_OPEN),
                $locked->suspended_at !== null => throw new InvalidArgumentException(self::ALREADY_SUSPENDED),
                default => null,
            };
            $locked->suspended_at = now();
            PayCodes::cancelAllAt($locked);
        });
    }

    public function reopen(Merchant $merchant, User $by, string $reason): void
    {
        $this->change($merchant, $by, $reason, Change::REOPENED, AuditAction::ShopReopened, function (Merchant $locked) {
            match (true) {
                $locked->left_at !== null => throw new InvalidArgumentException(self::CLOSED),
                $locked->suspended_at === null => throw new InvalidArgumentException(self::NOT_SUSPENDED),
                default => null,
            };
            $locked->suspended_at = null;
        });
    }

    /** Platform admin only: suspending never touches money that is owed. */
    public function pausePayouts(Merchant $merchant, User $by, string $reason): void
    {
        $this->ensurePlatformAdmin($by);
        $this->change($merchant, $by, $reason, Change::PAYOUTS_PAUSED, AuditAction::PayoutsPaused, function (Merchant $locked) {
            if ($locked->payouts_paused_at !== null) {
                throw new InvalidArgumentException(self::ALREADY_PAUSED);
            }
            $locked->payouts_paused_at = now();
        });
    }

    public function resumePayouts(Merchant $merchant, User $by, string $reason): void
    {
        $this->ensurePlatformAdmin($by);
        $this->change($merchant, $by, $reason, Change::PAYOUTS_RESUMED, AuditAction::PayoutsResumed, function (Merchant $locked) {
            if ($locked->payouts_paused_at === null) {
                throw new InvalidArgumentException(self::NOT_PAUSED);
            }
            $locked->payouts_paused_at = null;
        });

        $this->payouts->sendSafely($merchant);
    }

    /** The shop leaves for good: it closed, or it has a new owner, who applies as a new shop. Platform admin only. */
    public function close(Merchant $merchant, User $by, string $reason): void
    {
        $this->ensurePlatformAdmin($by);
        $this->change($merchant, $by, $reason, Change::CLOSED, AuditAction::ShopClosed, function (Merchant $locked) {
            match (true) {
                $locked->left_at !== null => throw new InvalidArgumentException(self::CLOSED),
                $locked->district_approved_at === null => throw new InvalidArgumentException(self::NEVER_JOINED),
                default => null,
            };
            // Never live: nothing is left to check. A live one still waits for its check before it is paid.
            if ($locked->live_at === null) {
                $locked->confirmation_needed_at = null;
            }
            $locked->left_at = now();
            PayCodes::cancelAllAt($locked);
            ShopChanges::withdrawAllAt($locked);
        });
    }

    /** Why this shop is sent nothing right now, or null. Read again right before each transfer. */
    public static function payoutHold(Merchant $merchant): ?string
    {
        $now = Merchant::whereKey($merchant->id)->first(['id', 'confirmation_needed_at', 'payouts_paused_at']);

        return match (true) {
            $now?->payouts_paused_at !== null => self::PAYOUT_WAITS,
            $now?->confirmation_needed_at !== null => ShopConfirmations::PAYOUT_WAITS,
            default => null,
        };
    }

    /** The reason given for the newest change of this kind: what the shop reads. */
    public static function reasonFor(Merchant $merchant, string $action): ?string
    {
        return Change::where('merchant_id', $merchant->id)->where('action', $action)->latest('id')->value('reason');
    }

    /** The same person, the same change, word for word: a form sent twice. */
    public static function isRepeat(Merchant $merchant, User $by, string $action, string $reason): bool
    {
        $newest = Change::where('merchant_id', $merchant->id)->latest('id')->first();

        return $newest?->action === $action && $newest->changed_by_user_id === $by->id && $newest->reason === trim($reason);
    }

    /** May this login change shops at all? The shared demo login only inside a sandbox: it would change the demo for everyone. */
    public static function mayManage(User $by): bool
    {
        return $by->hasRole(Role::BidAdmin, Role::PlatformAdmin) && ! $by->isReadOnly() && DemoLogins::mayChangeCreditSetting($by);
    }

    /** @param  Closure(Merchant): void  $decide  checks the locked shop and sets its columns */
    private function change(Merchant $merchant, User $by, string $reason, string $action, AuditAction $audit, Closure $decide): void
    {
        if (! $by->hasRole(Role::BidAdmin, Role::PlatformAdmin) || Gate::forUser($by)->denies('manage', $merchant)) {
            throw new LogicException('Only the shop\'s own BID admin or the platform admin changes a shop.');
        }
        if (! self::mayManage($by)) {
            throw new InvalidArgumentException(self::SHARED_LOGIN);
        }
        if (mb_strlen($reason = trim($reason)) < 5) {
            throw new InvalidArgumentException('Write at least 5 characters.');
        }

        DB::transaction(function () use ($merchant, $by, $reason, $action, $audit, $decide) {
            $locked = Merchant::whereKey($merchant->id)->lockForUpdate()->firstOrFail();
            $decide($locked);
            $locked->save();
            Change::create(['merchant_id' => $locked->id, 'action' => $action, 'reason' => $reason, 'changed_by_user_id' => $by->id]);
            AuditLog::record($audit, $by, $locked);
        });
        $merchant->refresh();
    }

    private function ensurePlatformAdmin(User $by): void
    {
        if (! $by->hasRole(Role::PlatformAdmin) || $by->isReadOnly()) {
            throw new LogicException('Only the platform admin pauses payouts or closes a shop.');
        }
    }
}
