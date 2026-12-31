<?php

namespace Tests;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AdminAuditEvent;
use App\Models\District;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Forms\FormKey;
use App\Services\Forms\FormSubmissions;
use App\Services\ReviewerLinks;
use App\Support\Confirmations;
use App\Support\CurrentOrganization;
use App\Support\PasswordAgain;
use App\Support\RequiredTwoStep;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionMethod;
use Tests\Attributes\OnlyOnMysql;
use Tests\Concerns\LoadsDemoDataOnce;
use Tests\Support\DatabaseLoginConnection;
use Tests\Support\OutsideServices;

abstract class TestCase extends BaseTestCase
{
    use LoadsDemoDataOnce;

    /** Off in tests of the one-time keys themselves (Tests\Concerns\SubmitsRealForms): they send only what is on the page. */
    protected bool $addFormKeys = true;

    /** Off in PasswordAgainTest: it sends only what it types. */
    protected bool $addPasswordAgain = true;

    /** On only in tests of the staff timeout (StaffTimeoutTest): others move the clock by days between two pages. */
    protected bool $staffTimeout = false;

    protected function setUp(): void
    {
        UserFactory::$roles = [];
        Connection::resolverFor('mysql', fn ($pdo, $database, $prefix, $config) => new DatabaseLoginConnection($pdo, $database, $prefix, $config));
        $this->leaveDemoDataBeforeRebuild();
        parent::setUp();
        if (! $this->staffTimeout) {
            config(['staff_session.idle_minutes' => 60 * 24 * 3660, 'staff_session.max_hours' => 24 * 3660]);
        }
        $this->rememberBootConfig();
        $this->app->afterResolving(FormSubmissions::class, $this->addMissingFormKey(...));
        Event::listen(RouteMatched::class, $this->addMissingPassword(...));
    }

    /** Runs once the app exists and before any database is built. */
    protected function setUpTraits()
    {
        if (config('database.default') !== 'mysql'
            && ((new ReflectionClass($this))->getAttributes(OnlyOnMysql::class) !== []
                || (new ReflectionMethod($this, $this->name()))->getAttributes(OnlyOnMysql::class) !== [])) {
            $this->markTestSkipped('Only checked against MySQL (the MySQL CI job).');
        }

        return parent::setUpTraits();
    }

    protected function tearDown(): void
    {
        $this->checkDemoTransaction();
        parent::tearDown();
        $this->failIfAnOutsideServiceWasCalled();
    }

    /** No test may contact a real outside service, even when the app copes with its silence (ADR 0057). */
    protected function failIfAnOutsideServiceWasCalled(): void
    {
        if (($hosts = OutsideServices::taken()) !== []) {
            self::fail(OutsideServices::sentence($hosts));
        }
    }

    /**
     * Most tests post straight to a route without opening its page. For those,
     * a form's one-time key (ADR 0052) is added as the controller starts, for
     * whoever is signed in. It proves nothing about the forms themselves:
     * FormKeyTest reads every one from its real page, with this turned off.
     */
    private function addMissingFormKey(): void
    {
        $action = FormSubmissions::ROUTES[request()->route()?->getName()] ?? null;
        if ($this->addFormKeys && $action !== null && ! request()->has(FormKey::FIELD) && request()->isMethod('POST')) {
            request()->merge([FormKey::FIELD => FormKey::make($action)]);
        }
    }

    /**
     * The riskiest actions ask for the password in their form (ADR 0056). A test that posts
     * straight to one gets the factory's password added. PasswordAgainTest checks each
     * action really asks, with this turned off.
     */
    private function addMissingPassword(RouteMatched $e): void
    {
        $key = self::PASSWORD_AGAIN[$e->route->getName()] ?? null;
        if ($this->addPasswordAgain && $key !== null && ! $e->request->has(PasswordAgain::FIELD)) {
            $e->request->merge([PasswordAgain::FIELD => [$key => 'password']]);
        }
    }

    /** Every route that asks for the password with a confirmation => its key. */
    protected const PASSWORD_AGAIN = [
        'admin.operating.sweep' => Confirmations::SWEEP,
        'admin.stripe-changes.collect' => Confirmations::COLLECT_SHORTFALL,
        'admin.stripe-changes.cover' => Confirmations::COVER_SHORTFALL,
        'admin.stripe-changes.pay-again' => Confirmations::PAY_AGAIN,
        'admin.shop-checks.confirm' => Confirmations::CONFIRM_SHOP,
        'bid-admin.shops.suspend' => Confirmations::SUSPEND_SHOP,
        'bid-admin.shops.reopen' => Confirmations::REOPEN_SHOP,
        'bid-admin.shops.pause-payouts' => Confirmations::PAUSE_PAYOUTS,
        'bid-admin.shops.resume-payouts' => Confirmations::RESUME_PAYOUTS,
        'bid-admin.shops.close' => Confirmations::CLOSE_SHOP,
        'bid-admin.corrections.approve' => Confirmations::APPROVE_CORRECTION,
        'bid-admin.fees.store' => Confirmations::CHANGE_MERCHANT_FEE,
        'admin.invitations.store' => Confirmations::INVITE_BID_ADMIN,
        'admin.invitations.renew' => Confirmations::NEW_INVITATION_LINK,
        'admin.memberships.revoke' => Confirmations::REMOVE_MEMBERSHIP,
        'bid-admin.memberships.revoke' => Confirmations::REMOVE_MEMBERSHIP,
        'admin.sign-in-moves.complete' => Confirmations::FINISH_SIGN_IN_MOVE,
        'admin.reviewers.link' => Confirmations::NEW_REVIEWER_LINK,
    ];

    /**
     * Logs in as a user with $role, reusing one already created in this test
     * (so "who decided" stays the same person). A new employee login gets the
     * seeded demo wallet; the BID admin is Sam Taylor, as in the demo.
     */
    protected function signIn(Role $role): User
    {
        $user = $this->loginFor($role) ?? User::factory()->role($role)->create(match ($role) {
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
        $role = $this->roleOf($user);
        $organizations = match ($role) {
            Role::PlatformAdmin => [null],
            Role::BidAdmin => [District::where('slug', config('districts.default_slug'))->first()],
            Role::EmployerAdmin => [Employer::orderBy('id')->first()],
            Role::Employee => [$user->employee()->first()?->employer],
            Role::Merchant => Merchant::where('user_id', $user->id)->orderBy('id')->get()->all(),
            default => [],
        };

        foreach ($organizations as $organization) {
            if ($organization !== null || $role === Role::PlatformAdmin) {
                OrganizationMembership::ensure($user, $role, $organization);
            }
        }
    }

    /**
     * The role a test login is for (users.role is retired, ADR 0047 step 11):
     * Judge for a reviewer, the role the factory made it for, else its default
     * membership's role, else the login's own wallet or shop, else Employee.
     */
    protected function roleOf(User $user): Role
    {
        return match (true) {
            $user->isReadOnly() => Role::Judge,
            UserFactory::roleOf($user) !== null => UserFactory::roleOf($user),
            $user->defaultMembership() !== null => $user->defaultMembership()->role,
            $user->merchant()->exists() => Role::Merchant,
            default => Role::Employee,
        };
    }

    /**
     * The audit log has exactly one line for $action (ADR 0056), by $by (a login,
     * or AdminAuditEvent::COMMAND, DEPLOY or VISITOR), about $about, with these details.
     */
    protected function assertAudited(AuditAction $action, User|string $by, ?Model $about = null, array $details = []): AdminAuditEvent
    {
        $lines = AdminAuditEvent::where('action', $action)->when($about, fn ($q) => $q->where('subject_id', $about->getKey()))->get();
        $this->assertCount(1, $lines, $action->value);
        $line = $lines->sole();
        $this->assertSame(is_string($by) ? [$by, null] : ['person', $by->id], [$line->actor_kind, $line->actor_user_id]);
        if ($about !== null) {
            $this->assertSame(Str::snake(class_basename($about)), $line->subject_type);
        }
        foreach ($details as $name => $value) {
            $this->assertSame($value, $line->details[$name] ?? null, $name);
        }

        return $line;
    }

    protected function assertNotAudited(AuditAction $action): void
    {
        $this->assertSame(0, AdminAuditEvent::where('action', $action)->count(), $action->value);
    }

    /** The lowest-id login in this test for $role: made by the factory for it, or holding an active membership with it. */
    protected function loginFor(Role $role): ?User
    {
        if ($role === Role::Judge) {
            return User::reviewers()->orderBy('id')->first();
        }
        $made = array_keys(array_filter(UserFactory::$roles, fn (Role $r) => $r === $role));
        $member = OrganizationMembership::active()->where('role', $role->value)->pluck('user_id')->all();
        $ids = array_unique([...$made, ...$member]);

        return $ids === [] ? null : User::notReviewers()->whereIn('id', $ids)->orderBy('id')->first();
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
        $this->giveTwoStep($user);

        return parent::actingAs($user, $guard);
    }

    /**
     * Staff pages need two-step sign-in and a code given in this session (ADR
     * 0056): a staff test login gets both, as after a real sign-in.
     * actingAsWithoutTwoStep() to skip; a test that posts to /login gets nothing.
     */
    private function giveTwoStep(Authenticatable $user): void
    {
        if (! $user instanceof User || ! $user->exists || ! Schema::hasTable('organization_memberships')) {
            return;
        }
        app(CurrentOrganization::class)->forget();
        if (! app(RequiredTwoStep::class)->appliesTo($user) || ! $user->mayUseTwoStepSignIn()) {
            return;
        }
        if (! $user->hasEnabledTwoFactorAuthentication()) {
            $user->forceFill(['two_factor_secret' => encrypt('NOTAREALKEYEXAMP'), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->saveQuietly();
        }
        $this->withSession([RequiredTwoStep::SESSION_KEY => $user->id]);
    }

    /** Signs in as $user exactly as it is, with no two-step sign-in and no code given (ADR 0056). */
    protected function actingAsWithoutTwoStep(User $user): static
    {
        return parent::actingAs($user);
    }

    /** Signs in as $user exactly as it is: no membership is added (the not-linked page). */
    protected function actingAsWithoutMembership(User $user, $guard = null): static
    {
        $this->giveTwoStep($user);

        return parent::actingAs($user, $guard);
    }
}
