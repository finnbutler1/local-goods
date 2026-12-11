<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Enums\Role;
use App\Models\Partnership;
use App\Support\Confirmations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\TwoTenants;
use Tests\TestCase;

/**
 * ADR 0047, step 0: one organization can't change another's data. Every
 * write route with a bound model (so a route added later is covered) is
 * posted by each of tenant A's roles against tenant B's row, and the other
 * way round, with input a form would accept. A few write routes with no
 * bound model act on "the first employer", "the default district" or the
 * demo world; they are posted too (UNBOUND).
 *
 * A leak is a change to the other tenant's rows (the request runs inside a
 * transaction that is rolled back afterwards), or a 2xx answer. A refusal is
 * anything else (404, 403, or a redirect with an error), and nothing of the
 * other tenant's changes. The platform admin is global by design and isn't
 * posted as (ADR 0047 §2.5).
 *
 * Nothing can reach Stripe, Anthropic or DC GIS (TwoTenants): stray HTTP
 * fails, Claude and Stripe are fakes and the Stripe keys stay unset.
 */
class TenantWriteIsolationTest extends TestCase
{
    use RefreshDatabase, SeedsOnAFixedDate, TwoTenants;

    /**
     * "<route name> as <tenant>:<role>" => [where the leak comes from
     * (file:line), the ADR 0047 step that fixes it, why].
     *
     * @var array<string, array{0: string, 1: int, 2: string}>
     */
    private const KNOWN_WRITE_LEAKS = [
        'bid-admin.applications.approve as A:bid_admin' => ['app/Providers/AppServiceProvider.php:90', 2, "decide-merchant-applications checks the role only, not the application's district."],
        'bid-admin.applications.approve as B:bid_admin' => ['app/Providers/AppServiceProvider.php:90', 2, "decide-merchant-applications checks the role only, not the application's district."],
        'bid-admin.applications.check as A:bid_admin' => ['app/Providers/AppServiceProvider.php:90', 2, "decide-merchant-applications checks the role only, not the application's district."],
        'bid-admin.applications.check as B:bid_admin' => ['app/Providers/AppServiceProvider.php:90', 2, "decide-merchant-applications checks the role only, not the application's district."],
        'bid-admin.applications.decline as A:bid_admin' => ['app/Providers/AppServiceProvider.php:90', 2, "decide-merchant-applications checks the role only, not the application's district."],
        'bid-admin.applications.decline as B:bid_admin' => ['app/Providers/AppServiceProvider.php:90', 2, "decide-merchant-applications checks the role only, not the application's district."],
        'bid-admin.approve as A:bid_admin' => ['app/Policies/RedemptionPolicy.php:16', 2, "RedemptionPolicy::review checks the role only, not the payment's district."],
        'bid-admin.approve as B:bid_admin' => ['app/Policies/RedemptionPolicy.php:16', 2, "RedemptionPolicy::review checks the role only, not the payment's district."],
        'bid-admin.collusion-example as B:bid_admin' => ['app/Services/Fraud/CollusionExample.php:34', 3, 'Any BID admin runs the example at Farragut Grind in the demo district.'],
        'bid-admin.deny as A:bid_admin' => ['app/Policies/RedemptionPolicy.php:16', 2, "RedemptionPolicy::review checks the role only, not the payment's district."],
        'bid-admin.deny as B:bid_admin' => ['app/Policies/RedemptionPolicy.php:16', 2, "RedemptionPolicy::review checks the role only, not the payment's district."],
        'bid-admin.partnership.store as B:bid_admin' => ['app/Http/Controllers/BidAdmin/PartnershipController.php:57', 2, "Every BID admin changes the default district's partnership."],
        'employer.allocations.store as B:employer_admin' => ['app/Http/Controllers/Employer/EmployerDashboardController.php:57', 1, 'Every HR admin gives credits from the first employer.'],
        'employer.correction.store as B:employer_admin' => ['app/Http/Controllers/CorrectionRequestController.php:62', 1, "Every HR admin asks for the first employer's unspent credits back."],
        'employer.program.update as B:employer_admin' => ['app/Http/Controllers/Employer/EmployerDashboardController.php:57', 1, "Every HR admin changes the first employer's program."],
        'employer.purchases.cancel as B:employer_admin' => ['app/Http/Controllers/Employer/EmployerDashboardController.php:57', 1, "Every HR admin cancels the first employer's purchase."],
        'employer.purchases.pay as B:employer_admin' => ['app/Http/Controllers/Employer/EmployerDashboardController.php:57', 1, "Every HR admin pays the first employer's purchase."],
        'employer.purchases.store as B:employer_admin' => ['app/Http/Controllers/Employer/EmployerDashboardController.php:57', 1, 'Every HR admin buys credits for the first employer.'],
    ];

    /** Routes no tenant reaches: the webhook (no session, signature only), local file uploads, the old /demo redirect. */
    private const NOT_POSTED = ['stripe.webhook', 'storage.local.upload'];

    /** Which of the other tenant's rows a route parameter takes, where it isn't the parameter's own name. */
    private const ID_FOR_ROUTE = [
        'employee.correction.store' => 'clearedRedemption',
        'merchant.correction.redemption' => 'merchantRedemption',
    ];

    /** The confirmation key a route asks for (Confirmations), so the "Are you sure?" page isn't what stops it. */
    private const CONFIRM = [
        'employer.purchases.cancel' => Confirmations::CANCEL_PURCHASE,
        'merchant.redemption.cancel' => Confirmations::CANCEL_HELD_PAYMENT,
        'bid-admin.deny' => Confirmations::DENY_HELD_PAYMENT,
        'bid-admin.applications.decline' => Confirmations::DECLINE_APPLICATION,
        'bid-admin.corrections.reject' => Confirmations::REJECT_CORRECTION,
        'bid-admin.corrections.close' => Confirmations::CLOSE_CORRECTION,
    ];

    /** Correction requests take one of their own reasons (CorrectionReasons). */
    private const REASON = [
        'employee.correction.store' => 'wrong_amount',
        'merchant.correction.redemption' => 'wrong_amount',
        'merchant.correction.payout' => 'wrong_amount',
        'employer.correction.store' => 'bought_too_much',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->buildTwoTenants();
    }

    public function test_no_write_reaches_the_other_tenant_beyond_the_known_leaks(): void
    {
        $found = $this->writeLeaks();

        $new = array_diff_key($found, self::KNOWN_WRITE_LEAKS);
        $fixed = array_diff_key(self::KNOWN_WRITE_LEAKS, $found);

        $this->assertSame([], $new, "New cross-tenant writes (fix them, or list them in KNOWN_WRITE_LEAKS with the ADR step that fixes them):\n"
            .collect($new)->map(fn ($what, $key) => "- {$key}: {$what}")->implode("\n"));
        $this->assertSame([], array_keys($fixed), 'These known leaks no longer happen: take them off KNOWN_WRITE_LEAKS.');
    }

    /** The detector must see a change, or the sweep would pass on a broken snapshot. */
    public function test_the_snapshot_sees_a_change_to_the_other_tenant(): void
    {
        $before = $this->tenantRows('B');
        DB::table('credit_purchases')->where('id', $this->tenantIds('B')['purchase'])->update(['reference' => 'changed']);

        $this->assertNotEquals($before, $this->tenantRows('B'));
    }

    public function test_the_known_leaks_name_real_files_and_steps(): void
    {
        foreach (self::KNOWN_WRITE_LEAKS as $key => [$at, $step, $why]) {
            $this->assertFileExists(base_path(explode(':', $at)[0]), "{$key}: {$at}");
            $this->assertContains($step, [1, 2, 3, 4, 9], "{$key}: step");
            $this->assertNotSame('', trim($why), "{$key}: reason");
        }
    }

    /** @return array<string, string> leak key => what happened */
    private function writeLeaks(): array
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $r) => $r->getName() !== null && str_contains($r->uri(), '{'))
            ->filter(fn (RoutingRoute $r) => array_diff($r->methods(), ['GET', 'HEAD', 'OPTIONS']) !== [])
            ->reject(fn (RoutingRoute $r) => in_array($r->getName(), self::NOT_POSTED, true));

        $this->assertGreaterThan(20, $routes->count(), 'The route list looks too short.');

        $found = [];
        foreach (['A', 'B'] as $tenant) {
            $other = self::otherTenant($tenant);

            foreach (self::TENANT_ROLES as $role) {
                $user = $this->tenantUser($tenant, $role);

                foreach ($routes as $route) {
                    $uri = $this->fillParameters($route, $other);
                    if ($uri === null) {
                        continue;   // the other tenant has no such row (tenant B's merchant has no menu)
                    }

                    foreach (array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) as $method) {
                        $what = $this->attempt($user, $method, $uri, $this->input($route->getName()), $other);
                        if ($what !== null) {
                            $found["{$route->getName()} as {$tenant}:{$role->value}"] = "{$method} /{$uri}: {$what}";
                        }
                    }
                }

                foreach ($this->unbound($role, $other) as $name => $input) {
                    $route = Route::getRoutes()->getByName($name);
                    $what = $this->attempt($user, 'POST', $route->uri(), $input, $other);
                    if ($what !== null) {
                        $found["{$name} as {$tenant}:{$role->value}"] = "POST /{$route->uri()}: {$what}";
                    }
                }
            }
        }

        ksort($found);

        return $found;
    }

    /** Null when refused and nothing of $other changed; otherwise what happened. */
    private function attempt($user, string $method, string $uri, array $input, string $other): ?string
    {
        $before = $this->tenantRows($other);

        DB::beginTransaction();
        try {
            $response = $this->actingAs($user)->call($method, '/'.$uri, $input);
            $changed = array_keys(array_filter(
                $this->tenantRows($other),
                fn ($rows, $table) => $rows !== ($before[$table] ?? null),
                ARRAY_FILTER_USE_BOTH,
            ));
        } finally {
            DB::rollBack();
            $this->app['auth']->forgetGuards();
            $this->flushSession();
        }

        $status = $response->getStatusCode();

        return match (true) {
            $changed !== [] => "{$status}, changed ".implode(', ', $changed),
            $status >= 200 && $status < 300 => "{$status}, answered (no change)",
            default => null,
        };
    }

    /** The route's URI with the other tenant's ids, or null if it has no such row. */
    private function fillParameters(RoutingRoute $route, string $other): ?string
    {
        $ids = $this->tenantIds($other);
        $missing = false;

        $uri = preg_replace_callback('/\{(\w+)\??\}/', function ($m) use ($ids, $route, &$missing) {
            $key = self::ID_FOR_ROUTE[$route->getName()] ?? $m[1];
            if (array_key_exists($key, $ids)) {
                $missing = $missing || $ids[$key] === null;

                return (string) $ids[$key];
            }

            // Not a tenant's row (a judge, an adjudication case): those routes are the platform admin's.
            $table = (string) str($m[1])->plural()->snake();

            return (string) (Schema::hasTable($table) ? DB::table($table)->orderBy('id')->value('id') : null) ?? '1';
        }, $route->uri());

        return $missing ? null : $uri;
    }

    /** Input the route's form would accept, so validation isn't what stops it. */
    private function input(string $routeName): array
    {
        return array_filter([
            'reason' => self::REASON[$routeName] ?? 'Synthetic tenant isolation check.',
            'denial' => 'no_purchase',
            'note' => 'Synthetic note.',
            'amount' => '1.00',
            'name' => 'Synthetic item',
            'price' => '3.00',
            'comment' => 'Synthetic.',
            'status' => 'fixed',
            'confirmed' => self::CONFIRM[$routeName] ?? null,
        ], fn ($v) => $v !== null);
    }

    /**
     * Write routes with no bound model that act on "the first employer", the
     * default district or the demo world, with input their forms accept.
     *
     * @return array<string, array<string, mixed>>
     */
    private function unbound(Role $role, string $other): array
    {
        $otherEmployee = $this->tenants[$other]['employer']->employees()->orderBy('id')->value('id');
        $partnership = Partnership::forDistrict($this->tenants['A']['district']);
        $reviewed = (int) DB::table('partnership_changes')->where('partnership_id', $partnership->id)->max('id');

        return match ($role) {
            Role::EmployerAdmin => [
                'employer.purchases.store' => ['purchase_amount' => '100.00'],
                'employer.program.update' => ['monthly_allowance' => '99.00'],
                'employer.allocations.store' => ['mode' => 'individual', 'occasion' => Occasion::Recognition->value, 'amount' => '1.00', 'employee_id' => $otherEmployee],
                'employer.correction.store' => ['reason' => self::REASON['employer.correction.store'], 'note' => 'Synthetic note.'],
            ],
            Role::BidAdmin => [
                'bid-admin.partnership.store' => [
                    'reviewed_change_id' => $reviewed, 'confirm' => '1', 'status' => $partnership->status, 'starts_on' => $partnership->starts_on->format('Y-m-d'),
                    'revenue_share_bps' => 0, 'data_terms' => 'Synthetic data terms.', 'reason' => 'Synthetic tenant isolation check.',
                ],
                'bid-admin.collusion-example' => [],
            ],
            default => [],
        };
    }

    /**
     * Every row that belongs to $tenant: its employer and employees, their
     * purchases, allocations, ledger lines, payments, pay codes and
     * corrections; its district's merchants, payouts, menus, applications,
     * partnership and program fee; its contact message and feedback.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function tenantRows(string $tenant): array
    {
        $employer = $this->tenants[$tenant]['employer']->id;
        $district = $this->tenants[$tenant]['district']->id;
        $marker = self::markerOf($tenant);

        $employees = DB::table('employees')->where('employer_id', $employer)->pluck('id')->all();
        $merchants = DB::table('merchants')->where('district_id', $district)->pluck('id')->all();
        $redemptions = DB::table('redemptions')->whereIn('employee_id', $employees)->orWhereIn('merchant_id', $merchants)->pluck('id')->all();
        $corrections = DB::table('corrections')->where('employer_id', $employer)->orWhereIn('redemption_id', $redemptions)->orWhereIn('merchant_id', $merchants)->pluck('id')->all();
        $applications = DB::table('merchant_applications')->where('district_id', $district)->pluck('id')->all();
        $partnerships = DB::table('partnerships')->where('district_id', $district)->pluck('id')->all();

        $rows = fn (string $table, callable $where) => DB::table($table)->where($where)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        return [
            'employers' => $rows('employers', fn ($q) => $q->where('id', $employer)),
            'districts' => $rows('districts', fn ($q) => $q->where('id', $district)),
            'employees' => $rows('employees', fn ($q) => $q->whereIn('id', $employees)),
            'credit_purchases' => $rows('credit_purchases', fn ($q) => $q->where('employer_id', $employer)),
            'credit_allocations' => $rows('credit_allocations', fn ($q) => $q->where('employer_id', $employer)->orWhereIn('employee_id', $employees)),
            'credit_ledger_entries' => $rows('credit_ledger_entries', fn ($q) => $q->where('employer_id', $employer)->orWhereIn('employee_id', $employees)->orWhereIn('merchant_id', $merchants)),
            'redemptions' => $rows('redemptions', fn ($q) => $q->whereIn('id', $redemptions)),
            'redemption_decisions' => $rows('redemption_decisions', fn ($q) => $q->whereIn('redemption_id', $redemptions)),
            'pay_codes' => $rows('pay_codes', fn ($q) => $q->whereIn('employee_id', $employees)->orWhereIn('merchant_id', $merchants)),
            'corrections' => $rows('corrections', fn ($q) => $q->whereIn('id', $corrections)),
            'correction_actions' => $rows('correction_actions', fn ($q) => $q->whereIn('correction_id', $corrections)),
            'merchants' => $rows('merchants', fn ($q) => $q->whereIn('id', $merchants)),
            'merchant_payouts' => $rows('merchant_payouts', fn ($q) => $q->whereIn('merchant_id', $merchants)),
            'merchant_products' => $rows('merchant_products', fn ($q) => $q->whereIn('merchant_id', $merchants)),
            'merchant_applications' => $rows('merchant_applications', fn ($q) => $q->whereIn('id', $applications)),
            'merchant_application_events' => $rows('merchant_application_events', fn ($q) => $q->whereIn('merchant_application_id', $applications)),
            'partnerships' => $rows('partnerships', fn ($q) => $q->whereIn('id', $partnerships)),
            'partnership_changes' => $rows('partnership_changes', fn ($q) => $q->whereIn('partnership_id', $partnerships)),
            'bid_program_fee_payments' => $rows('bid_program_fee_payments', fn ($q) => $q->where('district_id', $district)),
            'contact_messages' => $rows('contact_messages', fn ($q) => $q->where('name', 'like', "{$marker}%")),
            'feedback' => $rows('feedback', fn ($q) => $q->where('comment', 'like', "{$marker}%")),
        ];
    }
}
