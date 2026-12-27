<?php

namespace App\Services\Audit;

use App\Enums\AuditAction;
use App\Models\AdminAuditEvent;
use App\Models\User;
use App\Support\RequiredTwoStep;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Fortify;

/**
 * Staff sign-ins, passwords and two-step changes for the audit log (ADR
 * 0056), from the events Laravel and Fortify already send. Employees' and
 * merchants' sign-ins and passwords are not written down; a two-step change
 * is, whoever's it is. Never the email typed, the password or a code.
 */
class RecordSignIns
{
    /** At most one failed-try line per account in this many minutes, so nobody can fill the log by guessing. */
    public const FAILED_EVERY_MINUTES = 15;

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Login::class, function (Login $e) {
            $remembered = Auth::guard('web')->viaRemember();
            // A "Keep me logged in" cookie opens nothing for staff (RequireTwoStepSignIn): not a sign-in.
            if ($e->guard === 'web' && ! ($remembered && app(RequiredTwoStep::class)->appliesTo($e->user))) {
                $this->staff(AuditAction::SignedIn, $e->user, ['remembered' => $remembered]);
            }
        });
        $events->listen(Logout::class, function (Logout $e) {
            if ($e->guard === 'web') {
                $this->staff(AuditAction::SignedOut, $e->user);
            }
        });
        $events->listen(Failed::class, function (Failed $e) {
            $typed = $e->credentials[Fortify::username()] ?? null;
            $this->failed($e->user ?? (is_string($typed) ? User::where('email', Str::lower($typed))->first() : null), 'password');
        });
        $events->listen(TwoFactorAuthenticationFailed::class, fn (TwoFactorAuthenticationFailed $e) => $this->failed($e->user, 'code'));

        $events->listen(PasswordUpdatedViaController::class, fn (PasswordUpdatedViaController $e) => $this->staff(AuditAction::PasswordChanged, $e->user, ['how' => 'account-page']));
        $events->listen(PasswordReset::class, fn (PasswordReset $e) => $this->staff(AuditAction::PasswordChanged, $e->user, ['how' => 'emailed-link']));

        $events->listen(TwoFactorAuthenticationConfirmed::class, fn (TwoFactorAuthenticationConfirmed $e) => $this->write(AuditAction::TwoStepOn, $e->user, ['platform_admin' => $e->user->isPlatformAdmin()]));
        $events->listen(TwoFactorAuthenticationDisabled::class, function (TwoFactorAuthenticationDisabled $e) {
            if ($e->user->wasChanged('two_factor_confirmed_at')) {   // cancelling an unfinished setup turns nothing off
                $this->write(AuditAction::TwoStepOff, $e->user, ['platform_admin' => $e->user->isPlatformAdmin()]);
            }
        });
        $events->listen(RecoveryCodesGenerated::class, fn (RecoveryCodesGenerated $e) => $this->write(AuditAction::RecoveryCodesMade, $e->user, ['platform_admin' => $e->user->isPlatformAdmin()]));
        $events->listen(RecoveryCodeReplaced::class, fn (RecoveryCodeReplaced $e) => $this->write(AuditAction::RecoveryCodeUsed, $e->user));
    }

    private function staff(AuditAction $action, mixed $user, array $details = []): void
    {
        if ($user instanceof User && $user->isStaff()) {
            $this->write($action, $user, $details);
        }
    }

    private function write(AuditAction $action, User $user, array $details = []): void
    {
        AuditLog::record($action, $user, $user, $details);
    }

    /** Nobody is signed in yet, so the line says "someone" and which account they tried. */
    private function failed(?User $user, string $step): void
    {
        if ($user === null || ! $user->isStaff() || AuditLog::hasRecent(AuditAction::SignInFailed, $user, self::FAILED_EVERY_MINUTES)) {
            return;
        }
        AuditLog::record(AuditAction::SignInFailed, AdminAuditEvent::VISITOR, $user, ['step' => $step]);
    }
}
