<?php

namespace Tests;

use App\Enums\Role;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\ReviewerLinks;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Logs in as a user with $role, reusing one already created in this test
     * (so "who decided" stays the same person). A new employee login gets the
     * seeded demo wallet; the BID admin is Sam Taylor, as in the demo.
     */
    protected function signIn(Role $role): User
    {
        $user = User::where('role', $role)->orderBy('id')->first() ?? User::factory()->role($role)->create(match ($role) {
            Role::Employee => ['name' => 'Jordan Rivera'],
            Role::BidAdmin => ['name' => 'Sam Taylor'],
            // Fixed: a random Faker name could be "Jordan …", which the
            // merchant page tests must only ever see from the customer.
            Role::Merchant => ['name' => 'Quincy Thackeray'],
            default => [],
        });

        if ($role === Role::Employee && ! $user->employee()->exists()) {
            Employee::whereNull('user_id')->orderBy('id')->first()?->update(['user_id' => $user->id]);
        }

        if ($role === Role::Merchant && ! $user->merchant()->exists()) {
            Merchant::whereNull('user_id')->where('name', config('demo.accounts.merchant.business'))
                ->first()?->update(['user_id' => $user->id]);
        }

        $this->giveMembership($user);
        $this->actingAs($user);

        return $user;
    }

    /**
     * The membership today's links imply (ADR 0047), as the migration's
     * backfill and the demo seeders make them: an HR admin manages the
     * lowest-id employer, a BID admin the default district. Nothing when
     * the organization doesn't exist yet. Judges get none.
     */
    protected function giveMembership(User $user): void
    {
        $organizations = match ($user->role) {
            Role::PlatformAdmin => [null],
            Role::BidAdmin => [District::where('slug', config('districts.default_slug'))->first()],
            Role::EmployerAdmin => [Employer::orderBy('id')->first()],
            Role::Employee => [$user->employee()->first()?->employer],
            Role::Merchant => Merchant::where('user_id', $user->id)->orderBy('id')->get()->all(),
            default => [],
        };

        foreach ($organizations as $organization) {
            if ($organization !== null || $user->role === Role::PlatformAdmin) {
                OrganizationMembership::ensure($user, $user->role, $organization);
            }
        }
    }

    /**
     * assertSame, except the keys of an object may come in any order. MySQL's
     * JSON columns (signals, tax_lines, plan) give an object's keys back in
     * their own order (shorter keys first) while SQLite keeps ours. Values
     * are still compared strictly, keys must match exactly, and lists keep
     * their order.
     */
    protected function assertSameIgnoringKeyOrder(mixed $expected, mixed $actual, string $message = ''): void
    {
        $this->assertSame(self::sortKeys($expected), self::sortKeys($actual), $message);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::sortKeys(...), $value);
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    /**
     * Reviewers (judges) only ever sign in with their magic link, and their
     * session is ended unless it carries that link's fingerprint. Acting as a
     * judge in a test gives them a link and that fingerprint, like a real
     * sign-in. Use be() for a judge session without one.
     */
    public function actingAs(Authenticatable $user, $guard = null)
    {
        if ($user instanceof User && $user->isReadOnly()) {
            $links = app(ReviewerLinks::class);

            if ($user->invite_token_hash === null && ! $user->isRevoked()) {
                $links->newLink($user);
            }

            $this->withSession([ReviewerLinks::SESSION_KEY => $links->sessionFingerprint($user)]);
        } elseif ($user instanceof User && $user->exists && ! $user->memberships()->exists()) {
            // Every role page needs a membership (ADR 0047 step 5), and every place
            // that makes a login makes one: a test login gets the one its role
            // would have. actingAsWithoutMembership() for a login with none.
            $this->giveMembership($user);
        }

        return parent::actingAs($user, $guard);
    }

    /** Signs in as $user exactly as it is: no membership is added (the not-linked page). */
    protected function actingAsWithoutMembership(User $user, $guard = null): static
    {
        return parent::actingAs($user, $guard);
    }
}
