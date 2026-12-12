<?php

namespace App\Services\Employers;

use App\Enums\Occasion;
use App\Enums\Role;
use App\Models\Employer;
use App\Models\EmployerTermsAcceptance;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Sandbox\Sandbox;
use App\Support\DemoLogins;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The employer terms gate (ADR 0047 §3, step 8). An employer that must
 * accept the terms can look around but can't buy credits, give credits,
 * invite people or raise its program until an HR admin accepts the current
 * version: name, job title and "I can act for this organization", stored
 * with the time, the version and the login.
 *
 * Who must accept: every real employer, and every employer that came
 * through sign-up (a sandbox one too). The seeded demo employers are
 * exempt: they are fictional, so an acceptance would be a fake record by
 * a fictional person, and the shared demo HR login must keep working on
 * the live site when the terms version changes.
 *
 * Anything that stops, lowers or exits always works (cancel a purchase,
 * revoke an invite, remove access, ask for unspent credits back, lower or
 * pause the program).
 */
class EmployerTerms
{
    public const PENDING = 'Accept the employer terms first: until then you can look around but not buy, give or invite.';

    public const CHANGED = 'The employer terms changed on %s: accept them again to keep buying, giving and inviting.';

    public const NOT_HR_ADMIN = 'Only an HR admin of this organization can accept its terms.';

    public const DEMO_LOGIN = 'The shared demo logins can\'t accept terms on the live site.';

    public const ACCEPTED = 'Thanks: the employer terms are accepted. You can buy and give credits and invite people now.';

    public static function version(): string
    {
        return (string) config('employer_signup.terms_version');
    }

    public static function required(Employer $employer): bool
    {
        return ! $employer->is_demo || $employer->application()->exists();
    }

    /** The newest acceptance, or null. */
    public static function latest(Employer $employer): ?EmployerTermsAcceptance
    {
        return EmployerTermsAcceptance::where('employer_id', $employer->id)->orderByDesc('id')->first();
    }

    public static function accepted(Employer $employer): bool
    {
        return ! self::required($employer) || self::latest($employer)?->terms_version === self::version();
    }

    public static function pending(?Employer $employer): bool
    {
        return $employer !== null && ! self::accepted($employer);
    }

    /** The sentence for a refused request: first time, or the terms changed since the last acceptance. */
    public static function message(Employer $employer): string
    {
        return self::latest($employer) !== null
            ? sprintf(self::CHANGED, CarbonImmutable::parse(self::version())->format('F j, Y'))
            : self::PENDING;
    }

    /**
     * Records an acceptance of the current version. Locks the employer row
     * and checks, inside the lock, that $user is an active HR admin of it.
     *
     * @throws InvalidArgumentException
     */
    public function accept(Employer $employer, User $user, string $name, string $title): EmployerTermsAcceptance
    {
        if ($user->isReadOnly()) {
            throw new InvalidArgumentException(self::NOT_HR_ADMIN);
        }
        if (! Sandbox::active() && DemoLogins::isSharedLogin($user)) {
            throw new InvalidArgumentException(self::DEMO_LOGIN);
        }

        return DB::transaction(function () use ($employer, $user, $name, $title) {
            Employer::whereKey($employer->id)->lockForUpdate()->firstOrFail();
            $member = OrganizationMembership::matching($user->id, OrganizationMembership::TYPE_EMPLOYER, $employer->id, Role::EmployerAdmin->value)
                ->active()->exists();
            if (! $member) {
                throw new InvalidArgumentException(self::NOT_HR_ADMIN);
            }

            return EmployerTermsAcceptance::create([
                'employer_id' => $employer->id, 'terms_version' => self::version(), 'accepted_by_user_id' => $user->id,
                'accepted_by_name' => trim($name), 'accepted_by_title' => trim($title), 'accepted_at' => now(),
            ]);
        });
    }

    /**
     * Whether saving $update (the program form's columns) would raise or
     * start anything: the monthly allowance up, an occasion switched on or
     * up, the monthly budget raised or its cap removed. Lowering, switching
     * off and adding or lowering a cap don't.
     *
     * @param  array<string, int|null>  $update
     */
    public static function raises(Employer $employer, array $update): bool
    {
        $int = fn ($v) => $v === null ? null : (int) $v;
        $up = fn ($before, $after) => $int($after) !== null && ($int($before) === null || $int($after) > $int($before));

        if ($up($employer->monthly_allowance_cents, $update['monthly_allowance_cents'] ?? $employer->monthly_allowance_cents)) {
            return true;
        }
        foreach (Occasion::optional() as $occasion) {
            $column = $occasion->column();
            if (array_key_exists($column, $update) && $up($employer->{$column}, $update[$column])) {
                return true;
            }
        }
        if (array_key_exists('monthly_budget_cents', $update)) {
            $before = $int($employer->monthly_budget_cents);
            $after = $int($update['monthly_budget_cents']);
            if ($before !== null && ($after === null || $after > $before)) {
                return true;   // the cap raised or removed
            }
        }

        return false;
    }
}
