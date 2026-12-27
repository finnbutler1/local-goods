<?php

namespace App\Console\Commands;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AdminAuditEvent;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\DemoLogins;
use App\Support\DemoMailGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Moves the platform admin's own login to a real inbox (ADR 0047 step 10),
 * so "Send a test email to me" reaches someone. A dry run unless --apply.
 * Changes only the email column of the one platform-admin login whose
 * address is exactly `from`, and clears its email_verified_at and any
 * password reset link. Refuses, writing nothing, a demo, sandbox, retired or
 * reserved example address, a shared demo login's address, an address
 * another account uses, and a judge or removed login. Never prints an
 * address; logs the login's id only.
 *
 * Then set PLATFORM_ADMIN_EMAIL in Beanstalk to the same new address: the
 * deploy step finds logins by that address, and with the old one it would
 * make a second platform admin.
 */
class ChangePlatformAdminEmail extends Command
{
    protected $signature = 'admin:change-email
        {from : The platform admin login\'s current email address}
        {to : The real inbox to move it to}
        {--apply : Write the change (without it, nothing is written)}';

    protected $description = 'Move the platform admin login to a real email address (dry run unless --apply)';

    public function handle(): int
    {
        $from = strtolower(trim((string) $this->argument('from')));
        $to = strtolower(trim((string) $this->argument('to')));

        if (($problem = $this->refusal($from, $to)) !== null) {
            $this->error('Refused: '.$problem.' Nothing was written.');

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            $this->info('Dry run: would change the email address of platform admin login #'.$this->login($from)->id.'. Nothing was written. Add --apply to make the change.');

            return self::SUCCESS;
        }

        $id = DB::transaction(function () use ($from, $to) {
            $user = $this->login($from, lock: true);
            if ($user === null || User::where('email', $to)->lockForUpdate()->exists()) {
                return null;   // changed under us: nothing written
            }
            $user->timestamps = false;
            $user->forceFill(['email' => $to, 'email_verified_at' => null])->save();
            AuditLog::record(AuditAction::PlatformAdminEmailMoved, AdminAuditEvent::COMMAND, $user);
            DB::table((string) config('auth.passwords.users.table', 'password_reset_tokens'))->where('email', $from)->delete();

            return $user->id;
        });

        if ($id === null) {
            $this->error('Refused: the login or the new address changed while this ran. Nothing was written.');

            return self::FAILURE;
        }

        Log::info('Platform admin login moved to a new email address.', ['user_id' => $id]);
        $this->info("Done: platform admin login #{$id} has its new email address.");
        $this->warn('Now set PLATFORM_ADMIN_EMAIL in Beanstalk to the same new address, or the next deploy makes a second platform admin login at the old one.');

        return self::SUCCESS;
    }

    private function refusal(string $from, string $to): ?string
    {
        if (! filter_var($from, FILTER_VALIDATE_EMAIL) || ! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return 'give two email addresses: the current one, then the new one.';
        }
        if ($from === $to) {
            return 'the new address is the same as the current one.';
        }
        if (DemoMailGuard::isBlocked($to)) {
            return 'the new address is on a demo, sandbox, retired or reserved example domain, which never receives email.';
        }
        if (DemoLogins::isSharedEmail($to)) {
            return 'the new address belongs to a shared demo login.';
        }
        if (User::where('email', $to)->exists()) {
            return 'another account already uses the new address.';
        }
        $user = $this->login($from);
        if ($user === null) {
            return 'no platform admin login has exactly that current address.';
        }
        if ($user->isReadOnly() || $user->revoked_at !== null || DemoLogins::isSharedLogin($user)) {
            return 'that login is a judge, removed or a shared demo login.';
        }

        return null;
    }

    private function login(string $email, bool $lock = false): ?User
    {
        // An active platform membership (users.role is retired, ADR 0047 step 11).
        $user = User::whereHas('memberships', fn ($q) => $q->where('organization_type', OrganizationMembership::TYPE_PLATFORM)->active())
            ->where('email', $email)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();

        return $user?->email === $email ? $user : null;   // MySQL's comparison ignores case
    }
}
