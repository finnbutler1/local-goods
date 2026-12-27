<?php

namespace Database\Seeders;

use App\Enums\AuditAction;
use App\Enums\ReviewerType;
use App\Enums\Role;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Auth\UserSessions;
use App\Support\CurrentOrganization;
use App\Support\DemoLogins;
use App\Support\RetiredDemoAccounts;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates or updates one demo login per role from config/demo.php. Safe to run
 * on every deploy: accounts are matched by email, a changed password in the
 * environment replaces the old one, and nothing is ever deleted. Accounts with
 * a blank password are skipped. The judge account is the shared Public
 * judge access reviewer, which has no password at all (see seedPublicReviewer).
 */
class DemoAccountSeeder extends Seeder
{
    /**
     * @return array{saved: list<string>, skipped: list<string>, needs_email_update: list<string>}
     */
    public function run(): array
    {
        $saved = [];
        $skipped = [];
        $needsEmailUpdate = [];

        foreach (config('demo.accounts') as $role => $account) {
            // Retired logins (the old Casey Brooks judge) are never created again.
            if (RetiredDemoAccounts::isRetired($account['email'])) {
                $skipped[] = $role;

                continue;
            }

            if ($role === Role::Judge->value) {
                self::seedPublicReviewer($account);
                $saved[] = $role;

                continue;
            }

            if (blank($account['password'] ?? null)) {
                $skipped[] = $role;

                continue;
            }

            if (self::stillOnPreviousEmail($role, $account['email'])) {
                $needsEmailUpdate[] = $role;

                continue;
            }

            $user = User::firstOrNew(['email' => $account['email']]);
            $user->forceFill(['name' => $account['name']]);

            $passwordChanged = $user->exists && ! Hash::check($account['password'], $user->password);
            if (! $user->exists || $passwordChanged) {
                $user->password = $account['password']; // hashed by the model cast
            }

            // The four shared demo logins can never have two-step sign-in (one
            // person turning it on would lock out everyone else). Only these:
            // the platform admin's and every other account's columns are never touched.
            if (DemoLogins::isSharedEmail($account['email'])) {
                $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null]);
            }

            $user->save();
            // A password replaced from the environment ends that login's sessions, like any password change (ADR 0049).
            if ($passwordChanged) {
                app(UserSessions::class)->endAll($user);
                if ($user->isStaff()) {
                    AuditLog::record(AuditAction::PasswordChanged, AuditLog::whoeverIsHere(), $user, ['how' => 'beanstalk']);
                }
            }
            $saved[] = $role;
        }

        self::linkDemoEmployee();
        self::linkDemoMerchant();
        self::linkDemoStaff();

        return ['saved' => $saved, 'skipped' => $skipped, 'needs_email_update' => $needsEmailUpdate];
    }

    /** This role's login hasn't been moved by demo:update-emails yet: creating one at the new address would duplicate it. */
    private static function stillOnPreviousEmail(string $role, string $email): bool
    {
        $previous = config("demo.previous_emails.$role");

        return $previous !== null
            && ! User::where('email', $email)->exists()
            && User::notReviewers()->where('email', $previous)->exists();
    }

    /**
     * The one shared "Public judge access" reviewer, found by its type so
     * there is only ever one. Created if missing; an existing one keeps its
     * magic link (so the README link keeps working) and its revoked state.
     * Nobody knows its password, and reviewers can't log in with one anyway.
     */
    public static function seedPublicReviewer(array $account): void
    {
        $user = User::reviewers()->where('reviewer_type', ReviewerType::Public)->first()
            ?? User::firstOrNew(['email' => $account['email']]);

        if ($user->exists && ! $user->isReadOnly()) {
            return; // never turn someone else's login into the public reviewer
        }

        $user->forceFill([
            'name' => $account['name'],
            'is_reviewer' => true,
            'reviewer_type' => ReviewerType::Public,
            'invited_at' => $user->invited_at ?? now(),
        ]);
        $user->password ??= Str::random(64);
        $user->save();
    }

    /**
     * Gives the demo employee's login the seeded wallet (one employee in the MVP).
     * Runs here and after the demo data is seeded, so either order works.
     */
    public static function linkDemoEmployee(): void
    {
        $user = User::where('email', config('demo.accounts.employee.email'))->first();

        if ($user && ! $user->employee()->exists()) {
            // The demo world only (ADR 0047 step 3): the demo employer's first unlinked wallet.
            CurrentOrganization::demoEmployer()?->employees()->whereNull('user_id')->orderBy('id')->first()?->update(['user_id' => $user->id]);
        }

        $employer = $user?->employee()->first()?->employer;
        if ($user !== null && ! $user->isReadOnly() && $employer !== null) {
            OrganizationMembership::ensure($user, Role::Employee, $employer);
        }
    }

    /**
     * Gives the demo merchant login its business (config demo.accounts.merchant.business).
     * Runs here and after the demo data is seeded, so either order works.
     */
    public static function linkDemoMerchant(): void
    {
        $user = User::where('email', config('demo.accounts.merchant.email'))->first();

        if ($user && ! $user->merchant()->exists()) {
            Merchant::whereNull('user_id')->where('is_demo', true)->where('name', config('demo.accounts.merchant.business'))
                ->orderBy('id')->first()?->update(['user_id' => $user->id]);
        }

        if ($user !== null && ! $user->isReadOnly()) {
            foreach (Merchant::where('user_id', $user->id)->orderBy('id')->get() as $merchant) {
                OrganizationMembership::ensure($user, Role::Merchant, $merchant);
            }
        }
    }

    /**
     * The platform admin, BID admin and HR admin logins' memberships (ADR
     * 0047): the platform, the demo district and the demo employer
     * (demo.accounts.employer_admin.business). Skipped while the
     * organization doesn't exist yet; DatabaseSeeder calls this again after
     * seeding, so either order works. Never revives a revoked membership.
     */
    public static function linkDemoStaff(): void
    {
        $organizations = [
            Role::PlatformAdmin->value => fn () => null,
            Role::BidAdmin->value => fn () => CurrentOrganization::demoDistrict(),
            Role::EmployerAdmin->value => fn () => CurrentOrganization::demoEmployer(),
        ];

        foreach ($organizations as $role => $find) {
            $user = User::notReviewers()->where('email', config("demo.accounts.{$role}.email"))->first();
            $organization = $find();

            if ($user !== null && ($organization !== null || $role === Role::PlatformAdmin->value)) {
                OrganizationMembership::ensure($user, Role::from($role), $organization);
            }
        }
    }
}
