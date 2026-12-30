<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Where a link that can open an account may go (ADR 0061). The only place
 * that decides it, and the only writer of users.sign_in_email_untrusted_at.
 *
 * Once someone leaves a job, their old employer controls the work mailbox. So:
 * a confirmed personal address, if they have one, always; else the address
 * they sign in with, while it is trusted; else nowhere. Their password keeps
 * working either way.
 *
 * Moving out of a residential building is different (ADR 0062): the address is
 * the resident's own, so it stays trusted if they confirmed it. It never makes
 * an address trusted that leaving a job stopped.
 *
 * An address the person moved to themselves is both their sign-in and their
 * personal address: it is theirs, so leaving a job never distrusts it.
 */
class SignInEmail
{
    /** Where a link that opens the account may go, or null: nowhere. */
    public static function forLinks(User $user): ?string
    {
        return self::personal($user) ?? ($user->sign_in_email_untrusted_at === null ? $user->email : null);
    }

    public static function personal(User $user): ?string
    {
        return $user->personal_email_confirmed_at !== null ? $user->personal_email : null;
    }

    /** True when the address the person signs in with is their own, not a work one. */
    public static function isTheirOwn(User $user): bool
    {
        return self::personal($user) !== null && self::personal($user) === strtolower($user->email);
    }

    /** The person left, or their access was removed. Reset links already sent stop working too. Inside the caller's transaction. */
    public function stopTrusting(User $user): void
    {
        $row = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
        if ($row->sign_in_email_untrusted_at === null && ! self::isTheirOwn($row)) {
            $row->forceFill(['sign_in_email_untrusted_at' => now()])->save();
        }
        self::forgetResetLinks($row);
        $user->refresh();
    }

    /** A resident moved out. An address they confirmed is their own and stays as it is; one nobody confirmed stops, as for a job. Inside the caller's transaction. */
    public function movedOut(User $user): void
    {
        if (User::whereKey($user->id)->lockForUpdate()->firstOrFail()->email_verified_at === null) {
            $this->stopTrusting($user);
        }
    }

    /** Only the person, signed in and with their password: "this mailbox is mine to use". "They're back" never calls it. */
    public function trustAgain(User $user): void
    {
        DB::transaction(function () use ($user) {
            $row = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $row->forceFill(['sign_in_email_untrusted_at' => null])->save();
            self::forgetResetLinks($row);
        });
        $user->refresh();
    }

    public static function forgetResetLinks(User $user): void
    {
        DB::table(config('auth.passwords.users.table'))->where('email', $user->email)->delete();
    }
}
