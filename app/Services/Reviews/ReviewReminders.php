<?php

namespace App\Services\Reviews;

use App\Enums\EmailSendStatus;
use App\Enums\EmailType;
use App\Enums\Role;
use App\Mail\ReviewReminderEmail;
use App\Models\District;
use App\Models\EmailSend;
use App\Models\OrganizationMembership;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Email\EmailVerification;
use App\Services\Email\Outbox;
use App\Support\ReviewTimes;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Reminds the people who decide that payments are waiting (ADR 0059). It
 * reads and sends, nothing else: it can't approve, deny or change a payment.
 *
 * For each district and person: the first after the oldest payment has waited
 * 30 minutes, the next 4 hours after that one, then one a day, only from 8 AM
 * to 8 PM DC time. Each email covers everything waiting there.
 *
 * Never a burst: whether one is due is worked out from the last email that
 * went (email_sends), not from how many were missed. So after a quiet night,
 * a weekend or a stopped scheduler exactly one goes. And never two to the same
 * person about the same district within an hour, sent or failed.
 *
 * To the district's BID admins. To Local Goods too once the oldest has waited
 * a day, or from the start when no BID admin there can get email.
 */
class ReviewReminders
{
    public const FIRST_AFTER_MINUTES = 30;

    public const SECOND_AFTER_HOURS = 4;

    /** "One a day": an hour less than 24, so the time of day doesn't creep into the night. */
    public const THEN_EVERY_HOURS = 23;

    public const LOCAL_GOODS_AFTER_HOURS = 24;

    public const NEVER_WITHIN_MINUTES = 60;

    public const FROM_HOUR = 8;

    public const UNTIL_HOUR = 20;

    public function __construct(private Outbox $outbox) {}

    public static function isDaytime(): bool
    {
        $hour = now()->setTimezone('America/New_York')->hour;

        return $hour >= self::FROM_HOUR && $hour < self::UNTIL_HOUR;
    }

    /** @return array<string, int> how many emails ended with each status */
    public function send(): array
    {
        $counts = [];
        if (! self::isDaytime()) {
            return $counts;
        }
        foreach (District::orderBy('id')->get() as $district) {
            $waiting = Redemption::query()->inDistrict($district)->where('status', Redemption::STATUS_UNDER_REVIEW);
            $oldest = (clone $waiting)->min('created_at');
            if ($oldest === null) {
                continue;
            }
            $oldest = Carbon::parse($oldest);
            foreach ($this->recipients($district, $oldest) as $person) {
                if (! $this->isDue($person, $district, $oldest)) {
                    continue;
                }
                $mail = new ReviewReminderEmail($waiting->count(), ReviewTimes::waited($oldest), $district->name, route('bid-admin.dashboard'));
                $status = $this->outbox->send($mail, $person->email, $person, self::reference($district))->value;
                $counts[$status] = ($counts[$status] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /** @return Collection<int, User> */
    private function recipients(District $district, CarbonInterface $oldest): Collection
    {
        $bid = $this->withRole(Role::BidAdmin, $district->id);

        return $bid->isEmpty() || $oldest->lte(now()->subHours(self::LOCAL_GOODS_AFTER_HOURS))
            ? $bid->merge($this->withRole(Role::PlatformAdmin, null))->unique('id')->values()
            : $bid;
    }

    /** Only people an email can reach: not the shared demo logins, a removed login or an address nobody confirmed. */
    private function withRole(Role $role, ?int $organizationId): Collection
    {
        $ids = OrganizationMembership::where('role', $role->value)->where('organization_id', $organizationId)->active()->pluck('user_id');

        return User::whereIn('id', $ids)->orderBy('id')->get()
            ->reject(fn (User $user) => Outbox::refuses($user->email, $user) || EmailVerification::mustConfirm($user))->values()->toBase();
    }

    private function isDue(User $person, District $district, CarbonInterface $oldest): bool
    {
        if ($oldest->gt(now()->subMinutes(self::FIRST_AFTER_MINUTES))) {
            return false;
        }
        $mine = EmailSend::where('type', EmailType::ReviewReminder->value)->where('user_id', $person->id)->where('reference', self::reference($district));
        if ((clone $mine)->where('created_at', '>', now()->subMinutes(self::NEVER_WITHIN_MINUTES))->exists()) {
            return false;
        }
        // Only the ones since the oldest began to wait: an earlier queue is over.
        $sent = (clone $mine)->where('status', EmailSendStatus::Sent->value)->where('created_at', '>=', $oldest)->orderByDesc('id')->get(['id', 'created_at']);

        return match (true) {
            $sent->isEmpty() => true,
            $sent->count() === 1 => $sent->first()->created_at->lte(now()->subHours(self::SECOND_AFTER_HOURS)),
            default => $sent->first()->created_at->lte(now()->subHours(self::THEN_EVERY_HOURS)),
        };
    }

    private static function reference(District $district): string
    {
        return "district:{$district->id}";
    }
}
