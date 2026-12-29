<?php

namespace App\Services\Districts;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Merchant;
use App\Models\MerchantStatusChange as Change;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Payments\MerchantPayouts;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * A person at Local Goods confirms each shop before it goes live (ADR 0058):
 * we can't read the business name a shop registers with Stripe, so nothing
 * compares it automatically.
 *
 * merchants.confirmation_needed_at is set while a shop waits. A new shop is
 * not live until it is confirmed. A live shop (after an approved change of
 * name or address) keeps selling, but MerchantPayouts sends it nothing: the
 * money stays owed. Only this class sets or clears that time. Shops from
 * before these checks have neither time and are not asked.
 */
class ShopConfirmations
{
    public const CHANGED = 'Something about this shop changed since you opened the page, so nothing was confirmed. Look at it again.';

    public const NOT_WAITING = 'This shop isn\'t waiting for a check.';

    public const STRIPE_NOT_READY = 'Stripe can\'t pay this shop right now, so it can\'t be confirmed yet. It has to finish its Stripe setup first.';

    /** On a payout that waits. The shop may read it. */
    public const PAYOUT_WAITS = 'Local Goods is checking this shop\'s details, so nothing was sent. The money is still owed.';

    public function __construct(private MerchantApplications $applications, private MerchantPayouts $payouts) {}

    /** Puts a shop in line. Inside the caller's transaction, with the shop locked. $by is empty when the app does it. */
    public static function wait(Merchant $locked, string $why, ?User $by = null): void
    {
        if ($locked->confirmation_needed_at !== null) {
            return;   // already waiting
        }
        $locked->forceFill(['confirmation_needed_at' => now()])->save();
        self::write($locked, Change::WAITING, $why, $by);
    }

    /** After an approved change of name or address: the check again, and no payouts until it is done. */
    public function askAgain(Merchant $merchant, User $by, string $why): void
    {
        DB::transaction(function () use ($merchant, $by, $why) {
            $locked = Merchant::whereKey($merchant->id)->lockForUpdate()->firstOrFail();
            // Already waiting: what was looked at has changed, so it starts over.
            $locked->confirmation_needed_at = null;
            self::wait($locked, $why, $by);
        });
    }

    /** What the page showed. A confirmation of anything else is refused. */
    public static function shown(Merchant $merchant): string
    {
        return hash('sha256', json_encode([$merchant->id, $merchant->confirmation_needed_at?->getTimestamp(), $merchant->name, $merchant->legal_name,
            $merchant->licence_number, $merchant->address, $merchant->stripe_account_id]));
    }

    /** The person's yes. A new shop goes live; a live one is paid what it is owed. */
    public function confirm(Merchant $merchant, User $by, string $reason, string $shown): void
    {
        $this->ensurePlatformAdmin($by);
        $reason = self::reason($reason);

        DB::transaction(function () use ($merchant, $by, $reason, $shown) {
            $locked = $this->waiting($merchant);
            if (! hash_equals(self::shown($locked), $shown)) {
                throw new InvalidArgumentException(self::CHANGED);
            }
            if (! $locked->isStripeOnboarded()) {
                throw new InvalidArgumentException(self::STRIPE_NOT_READY);
            }
            $locked->forceFill(['confirmation_needed_at' => null, 'confirmed_at' => now()])->save();
            if ($locked->isSettingUp()) {
                $this->applications->goLive($locked, $by);
            }
            self::write($locked, Change::CONFIRMED, $reason, $by);
            AuditLog::record(AuditAction::ShopConfirmed, $by, $locked);
        });

        $this->payouts->sendSafely($merchant->refresh());
    }

    /** Something doesn't fit. The shop reads the note and stays as it is. The same note again is a form sent twice: false. */
    public function tellShop(Merchant $merchant, User $by, string $note): bool
    {
        $this->ensurePlatformAdmin($by);
        $note = self::reason($note);

        return DB::transaction(function () use ($merchant, $by, $note) {
            $locked = $this->waiting($merchant);
            if (self::noteFor($locked) === $note) {
                return false;
            }
            self::write($locked, Change::PROBLEM, $note, $by);
            AuditLog::record(AuditAction::ShopCheckNoted, $by, $locked);

            return true;
        });
    }

    /** What the shop was last told during this check, or null. */
    public static function noteFor(Merchant $merchant): ?string
    {
        if ($merchant->confirmation_needed_at === null) {
            return null;
        }
        $newest = Change::where('merchant_id', $merchant->id)->latest('id')->first();

        return $newest?->action === Change::PROBLEM ? $newest->reason : null;
    }

    /** The same person confirming again, word for word: a form sent twice. */
    public static function isRepeat(Merchant $merchant, User $by, string $reason): bool
    {
        $newest = Change::where('merchant_id', $merchant->id)->latest('id')->first();

        return $newest?->action === Change::CONFIRMED && $newest->changed_by_user_id === $by->id && $newest->reason === trim($reason);
    }

    /** Read again right before money is sent. */
    public static function holdsPayouts(Merchant $merchant): bool
    {
        return Merchant::whereKey($merchant->id)->whereNotNull('confirmation_needed_at')->exists();
    }

    private function waiting(Merchant $merchant): Merchant
    {
        $locked = Merchant::whereKey($merchant->id)->lockForUpdate()->first();
        if ($locked?->confirmation_needed_at === null) {
            throw new InvalidArgumentException(self::NOT_WAITING);
        }

        return $locked;
    }

    private static function write(Merchant $merchant, string $action, string $reason, ?User $by): void
    {
        Change::create(['merchant_id' => $merchant->id, 'action' => $action, 'reason' => $reason, 'changed_by_user_id' => $by?->id]);
    }

    private function ensurePlatformAdmin(User $by): void
    {
        if (! $by->hasRole(Role::PlatformAdmin) || $by->isReadOnly()) {
            throw new LogicException('Only the platform admin confirms a shop.');
        }
    }

    private static function reason(string $reason): string
    {
        if (mb_strlen($reason = trim($reason)) < 5) {
            throw new InvalidArgumentException('Write at least 5 characters.');
        }

        return $reason;
    }
}
