<?php

namespace Tests\Feature;

use App\Enums\PayrollCorrectionKind;
use App\Enums\Role;
use App\Models\BidProgramFeePayment;
use App\Models\ContactMessage;
use App\Models\CreditAllocation;
use App\Models\District;
use App\Models\Employee;
use App\Models\EmployeeGroup;
use App\Models\Employer;
use App\Models\EmployerApplication;
use App\Models\Merchant;
use App\Models\MerchantChangeRequest;
use App\Models\PayrollCorrection;
use App\Models\SignInEmailChange;
use App\Models\User;
use App\Services\Adjudication\AdjudicationSetBuilder;
use App\Services\CreditLedger;
use App\Services\Districts\MerchantApplications;
use App\Services\Invitations\Invitations;
use App\Services\PayCodes;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\DuringJudging;
use Tests\Concerns\MakesStripeChanges;
use Tests\TestCase;

/**
 * No one reaches an area by typing its URL (ADR 0050, item 2).
 *
 * Every route under /admin, /bid-admin, /employer, /merchant and /employee
 * needs a signed-in login (auth) and the area's role (role:…), which reads the
 * current membership, so a removed membership ends access too
 * (MembershipEnforcementTest). The route list is read live, so a route added
 * later is covered. Then each route is tried signed out and as every role
 * that isn't allowed (the shared demo logins where they exist).
 *
 * Judges may GET the non-admin areas read-only ("view as"); their writes are
 * swept by JudgeReadOnlyTest.
 */
class RoleRouteCoverageTest extends TestCase
{
    use DuringJudging, MakesStripeChanges, RefreshDatabase;

    /** Area => the roles its routes may allow. */
    private const AREAS = [
        'admin' => [Role::PlatformAdmin],
        'bid-admin' => [Role::BidAdmin, Role::PlatformAdmin],
        'employer' => [Role::EmployerAdmin],
        'merchant' => [Role::Merchant],
        'employee' => [Role::Employee],
        // Their own pages (ADR 0066).
        'explore' => [Role::Employee],
        'shops' => [Role::Employee],
        'pay' => [Role::Employee],
        'wallet' => [Role::Employee],
    ];

    /** Routes in an area with no role middleware, each with where its check is and the test that proves it. */
    private const CHECKED_IN_CODE = [
        // A sandbox shares one session across roles, so the controller asks SaleAlert::merchantFor (403 for anyone else).
        'merchant/orders/new' => 'SaleAlert::merchantFor; test_the_new_orders_feed_refuses_everyone_but_a_merchant',
    ];

    private const IGNORED_TABLES = ['sessions', 'cache', 'cache_locks', 'migrations'];

    private const IGNORED_USER_COLUMNS = ['last_seen_at', 'previous_visit_at', 'first_login_at', 'updated_at'];

    public function test_every_area_route_needs_a_login_and_the_area_role(): void
    {
        $problems = [];
        $count = 0;

        foreach ($this->areaRoutes() as [$route, $area]) {
            $count++;
            $middleware = $route->gatherMiddleware();
            $roles = $this->rolesOf($route);

            if (array_key_exists($route->uri(), self::CHECKED_IN_CODE)) {
                if (! in_array('auth', $middleware, true)) {
                    $problems[] = "/{$route->uri()}: no auth";
                }

                continue;
            }

            if (! in_array('auth', $middleware, true)) {
                $problems[] = "/{$route->uri()}: no auth";
            }
            if ($roles === null) {
                $problems[] = "/{$route->uri()}: no role middleware";
            } elseif (($extra = array_filter($roles, fn (Role $r) => ! in_array($r, self::AREAS[$area], true))) !== []) {
                $problems[] = "/{$route->uri()}: lets in ".implode(', ', array_map(fn (Role $r) => $r->value, $extra));
            }
        }

        $this->assertGreaterThan(90, $count, 'The route list looks too short.');
        $this->assertSame([], $problems);
    }

    public function test_the_exceptions_are_short_and_still_exist(): void
    {
        $uris = array_map(fn ($pair) => $pair[0]->uri(), $this->areaRoutes());

        foreach (array_keys(self::CHECKED_IN_CODE) as $uri) {
            $this->assertContains($uri, $uris, "{$uri} is listed but no longer exists.");
        }
        $this->assertLessThanOrEqual(1, count(self::CHECKED_IN_CODE));
    }

    public function test_signed_out_every_area_route_sends_you_to_sign_in_and_changes_nothing(): void
    {
        $this->seedRows();
        $before = $this->snapshot();

        foreach ($this->areaRoutes() as [$route]) {
            foreach ($this->methods($route) as $method) {
                $uri = $this->fill($route);
                $this->app['auth']->forgetGuards();
                $response = $this->call($method, $uri, ['confirmed' => 'yes']);
                $this->assertTrue(
                    // After # may be which shop (OldWalletLinks::throughSignIn): that part stays in the browser.
                    strtok((string) $response->headers->get('Location'), '#') === route('login') || $response->getStatusCode() === 401,
                    "{$method} {$uri} signed out answered {$response->getStatusCode()}.",
                );
            }
        }

        $this->assertEquals($before, $this->snapshot(), 'A signed-out request changed data.');
    }

    public function test_every_wrong_role_is_refused_and_changes_nothing(): void
    {
        $this->seedRows();
        $logins = [];
        foreach (Role::cases() as $role) {
            $logins[$role->value] = $this->signIn($role);
        }
        $this->app['auth']->forgetGuards();
        $before = $this->snapshot();
        $tried = 0;

        foreach ($this->areaRoutes() as [$route, $area]) {
            if (array_key_exists($route->uri(), self::CHECKED_IN_CODE)) {
                continue;
            }

            foreach (Role::cases() as $role) {
                if (in_array($role, self::AREAS[$area], true)) {
                    continue;
                }

                foreach ($this->methods($route) as $method) {
                    // Judges may look at the non-admin areas (view as); never at /admin.
                    if ($role === Role::Judge && $method === 'GET' && $area !== 'admin') {
                        continue;
                    }

                    $uri = $this->fill($route);
                    $status = $this->actingAs($logins[$role->value])->call($method, $uri, ['confirmed' => 'yes'])->getStatusCode();
                    $this->assertSame(403, $status, "{$method} {$uri} as {$role->value} answered {$status}.");
                    $tried++;
                }
            }
        }

        $this->assertGreaterThan(300, $tried);
        $this->assertEquals($before, $this->snapshot(), 'A refused request changed data.');
    }

    public function test_the_new_orders_feed_refuses_everyone_but_a_merchant(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->getJson('/merchant/orders/new')->assertStatus(401);
        foreach (Role::cases() as $role) {
            $response = $this->actingAs($this->signIn($role))->getJson('/merchant/orders/new');
            $role === Role::Merchant ? $response->assertOk() : $response->assertForbidden();
        }
    }

    /** @return list<array{RoutingRoute, string}> */
    private function areaRoutes(): array
    {
        $found = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (preg_match('~^(admin|bid-admin|employer|merchant|employee|explore|shops|pay|wallet)(/|$|\.)~', $route->uri(), $m)) {
                $found[] = [$route, $m[1]];
            }
        }

        return $found;
    }

    /** @return list<Role>|null */
    private function rolesOf(RoutingRoute $route): ?array
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'role:')) {
                return array_map(fn ($r) => Role::from($r), explode(',', substr($middleware, 5)));
            }
        }

        return null;
    }

    /** @return list<string> */
    private function methods(RoutingRoute $route): array
    {
        return array_values(array_diff($route->methods(), ['HEAD', 'OPTIONS']));
    }

    /** The seed plus one row for every kind a route acts on, so no route answers 404 for want of a row. */
    private function seedRows(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = $this->signIn(Role::PlatformAdmin);
        $employer = Employer::orderBy('id')->firstOrFail();
        $merchant = Merchant::where('name', config('demo.accounts.merchant.business'))->firstOrFail();

        app(PayCodes::class)->issue(Employee::orderBy('id')->firstOrFail(), $merchant, 500);
        app(AdjudicationSetBuilder::class)->newDraft();
        app(CreditLedger::class)->requestPurchase($employer, 10000, 'MPG-TEST-ROUTES');
        app(MerchantApplications::class)->submit(['business_name' => 'Test Shop', 'address' => '1700 K St NW', 'category' => 'cafe',
            'contact_email' => 'shop@inbox.test', 'independence_answer' => 'One shop, locally owned, no franchise.'], District::default());
        EmployerApplication::create([
            'organization_name' => 'Test Employer', 'district_id' => District::default()->id, 'office_address' => '1700 K St NW',
            'latitude' => 38.90217607, 'longitude' => -77.0398332, 'contact_name' => 'Sam Example', 'contact_title' => 'HR Lead',
            'contact_email' => 'hr@inbox.test', 'headcount' => 20, 'status' => EmployerApplication::APPLIED,
            'status_token_hash' => hash('sha256', 'route-sweep-token'), 'terms_version' => '2026-12-12',
        ]);
        BidProgramFeePayment::create([
            'district_id' => District::default()->id, 'program_year' => 1, 'period_starts_on' => '2026-10-01', 'period_ends_on' => '2027-09-30',
            'tier' => 'Large', 'member_businesses' => 6000, 'amount_cents' => 500000, 'currency' => 'usd',
            'status' => BidProgramFeePayment::STATUS_PENDING, 'fee_key' => District::default()->id.':1', 'payment_token' => (string) Str::uuid(),
        ]);
        ContactMessage::create(['name' => 'Sam Example', 'email' => 'sam@inbox.test', 'sender_type' => 'employer', 'message' => 'Fake message for the route sweep.']);
        $admin->feedback()->create(['page_url' => url('/admin'), 'category' => 'functionality', 'rating' => 3, 'severity' => 'should_fix', 'comment' => 'Synthetic.']);
        app(Invitations::class)->create($admin, $employer, Role::EmployerAdmin, 'invited.hr@inbox.test');
        // A shop's open request for a new name (ADR 0058), so deciding and withdrawing have one to change.
        $asking = Merchant::where('name', 'Farragut Grind')->sole();
        MerchantChangeRequest::create(['merchant_id' => $asking->id, 'kind' => MerchantChangeRequest::NAME, 'old_details' => ['name' => $asking->name],
            'new_details' => ['name' => 'Example New Name', 'licence_number' => '400300000001', 'checks' => []], 'status' => MerchantChangeRequest::REQUESTED, 'requested_by_user_id' => $asking->user_id]);
        // A refund in Stripe with money still missing, so Collect and Cover have one to settle (ADR 0051).
        $this->stripeMovement($this->stripeChange());
        // A group (ADR 0061), so changing and archiving have one to change.
        EmployeeGroup::create(['employer_id' => Employer::orderBy('id')->value('id'), 'name' => 'Example group', 'monthly_cents' => 5000]);
        // Local Goods was asked to move a sign-in (ADR 0061), so confirming, refusing, finishing and stopping have one to change.
        SignInEmailChange::create(['user_id' => $moving = User::orderBy('id')->value('id'), 'open_user_id' => $moving, 'kind' => SignInEmailChange::BY_LOCAL_GOODS,
            'new_email' => 'own.address@inbox.test', 'token_hash' => hash('sha256', 'fake-sweep-token'), 'expires_at' => now()->addDays(14)]);
        // A correction for payroll (ADR 0065), so cancelling has one to change.
        $gift = CreditAllocation::orderBy('id')->firstOrFail();
        PayrollCorrection::create(['employer_id' => $gift->employer_id, 'credit_allocation_id' => $gift->id, 'kind' => PayrollCorrectionKind::GivenByMistake, 'once_ref' => "mistake:{$gift->id}:1"]);
        $this->app['auth']->forgetGuards();
    }

    /** The URI with real ids, so a missed check would reach a real row (not a 404). */
    private function fill(RoutingRoute $route): string
    {
        return '/'.preg_replace_callback('/\{(\w+)\??\}/', function ($m) use ($route) {
            if ($m[1] === 'candidate') {
                return 'MC-001';
            }
            $table = match ($m[1]) {
                'application' => str_contains($route->uri(), 'employer-applications') ? 'employer_applications' : 'merchant_applications',
                'membership' => 'organization_memberships',
                'purchase' => 'credit_purchases',
                'payment' => 'bid_program_fee_payments',
                'product' => 'merchant_products',
                'contactMessage' => 'contact_messages',
                'adjudicationCase' => 'adjudication_cases',
                default => (string) str($m[1])->snake()->plural(),
            };
            $id = Schema::hasTable($table) ? DB::table($table)->orderBy('id')->value('id') : null;
            $this->assertNotNull($id, "No {$table} row for /{$route->uri()}.");

            return (string) $id;
        }, $route->uri());
    }

    private function snapshot(): array
    {
        $tables = array_diff(array_map(fn ($t) => is_array($t) ? $t['name'] : $t, Schema::getTables()), self::IGNORED_TABLES);

        return collect($tables)->sort()->values()->mapWithKeys(fn (string $table) => [
            $table => DB::table($table)->get()->map(function ($row) use ($table) {
                $row = (array) $row;

                return $table === 'users' ? array_diff_key($row, array_flip(self::IGNORED_USER_COLUMNS)) : $row;
            })->all(),
        ])->all();
    }
}
