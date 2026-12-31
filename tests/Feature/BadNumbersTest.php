<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantProduct;
use App\Models\User;
use App\Support\Confirmations;
use App\Support\MerchantFee;
use App\Support\PaymentLimits;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * No negative, zero, fractional, huge or non-numeric quantity or amount gets
 * through (ADR 0050, item 6).
 *
 * Every number field people type is tried with each bad value. Each attempt
 * must be refused and change nothing; a control request with a good value
 * must change something, so it is the number that was refused. Limits:
 * money fields take dollars with at most 2 decimals and a fixed number of
 * digits (and are then checked against a balance, cap or stored amount);
 * quantities are whole numbers 0 to 20 (refund items 0 to 99); settings
 * have their own min and max.
 */
class BadNumbersTest extends TestCase
{
    use MakesCorrections, RefreshDatabase, SeedsOnAFixedDate, UsesFakeStripe;

    private const BAD_MONEY = ['-5', '-0.01', '0', '0.00', '1.555', '1e9', '1E3', '99999999', '99999999999999999999', 'abc', '1,000', '0x10', '$5', '5 dollars', 'NaN', 'INF'];

    private const BAD_QUANTITY = ['-5', '-1', '1.5', '1e9', '21', '99999999999999999999', 'abc', '0x10', 'NaN'];

    private const BAD_SETTING = ['-5', '1.5', '1e9', '99999999999999999999', 'abc', '0x10'];

    private const IGNORED_TABLES = ['sessions', 'cache', 'cache_locks', 'migrations'];

    private const IGNORED_USER_COLUMNS = ['last_seen_at', 'previous_visit_at', 'first_login_at', 'updated_at'];

    private Merchant $merchant;

    private MerchantProduct $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->merchant = $this->farragut();
        $this->product = $this->merchant->products()->available()->orderBy('id')->firstOrFail();
    }

    public function test_employee_amounts_and_quantities(): void
    {
        $employee = $this->signIn(Role::Employee);
        $redeem = fn (array $in) => ['POST', '/employee/redeem', ['merchant_id' => $this->merchant->id, ...$in]];
        $payCode = fn (array $in) => ['POST', '/employee/pay-code', ['pay_merchant_id' => $this->merchant->id, ...$in]];

        $this->check($employee, $redeem, 'amount', self::BAD_MONEY, '1.00');
        $this->check($employee, $payCode, 'amount', self::BAD_MONEY, '1.00');
        $this->check($employee, fn ($in) => $redeem(['items' => [$this->product->id => $in['q']]]), 'q', self::BAD_QUANTITY, '1');
        $this->check($employee, fn ($in) => $payCode(['items' => [$this->product->id => $in['q']]]), 'q', self::BAD_QUANTITY, '1');
    }

    public function test_employer_amounts(): void
    {
        $hr = $this->signIn(Role::EmployerAdmin);
        $enrolled = Employee::where('employer_id', Employer::orderBy('id')->value('id'))->receivingCredits()->orderBy('id')->firstOrFail();

        $this->check($hr, fn ($in) => ['POST', '/employer/purchases', $in], 'purchase_amount', self::BAD_MONEY, '50.00');
        $this->check($hr, fn ($in) => ['POST', '/employer/allocations', ['mode' => 'individual', 'tax_cover' => 'employee', 'employee_id' => $enrolled->id, 'occasion' => 'welcome', ...$in]], 'amount', self::BAD_MONEY, '1.00');
        $this->check($hr, fn ($in) => ['POST', '/employer/program', ['monthly_allowance' => $in['amount']]], 'amount', self::BAD_MONEY, '61.00');
    }

    public function test_merchant_menu_prices(): void
    {
        $merchant = $this->signIn(Role::Merchant);

        $this->check($merchant, fn ($in) => ['POST', '/merchant/menu', ['name' => 'Synthetic scone', ...$in]], 'price', self::BAD_MONEY, '3.25');
        $this->check($merchant, fn ($in) => ['POST', "/merchant/menu/{$this->product->id}", ['name' => $this->product->name, ...$in]], 'price', self::BAD_MONEY, '3.35');
    }

    public function test_admin_amounts_and_settings(): void
    {
        $this->fakeStripe();
        $admin = $this->admin();
        $this->actingAs($admin);   // two-step set up before anything is counted
        $correction = $this->refundRequest($this->cleared(1200));

        // A bare-amount refund: dollars, more than zero, at most what was paid (the decision service checks the cap).
        $this->check($admin, fn ($in) => ['POST', "/bid-admin/corrections/{$correction->id}/approve", ['reason' => 'Synthetic check of the amount.', 'confirmed' => Confirmations::APPROVE_CORRECTION, ...$in]], 'amount', [...self::BAD_MONEY, '12.01'], '1.00');

        $fee = MerchantFee::current();
        $this->check($admin, fn ($in) => ['POST', '/bid-admin/fees', ['fixed_cents' => 0, 'reason' => 'Synthetic fee check.', 'reviewed_change_id' => $fee->changeId, 'confirm' => '1', ...$in]], 'bps', [...self::BAD_SETTING, (string) (MerchantFee::MAX_BPS + 1)], '100');
        $limits = PaymentLimits::current();
        $this->check($admin, fn ($in) => ['POST', '/admin/payment-limits', ['daily_cents' => 7500, 'reason' => 'Synthetic limit check.', 'reviewed_change_id' => $limits->changeId, 'confirm' => '1', ...$in]], 'payment_cents', [...self::BAD_SETTING, '7501', (string) (PaymentLimits::MAX_CENTS + 1)], '4000');
        $this->check($admin, fn ($in) => ['POST', '/bid-admin/program-fee/district', ['program_starts_on' => '2026-10-01', 'reason' => 'Synthetic size check.', ...$in]], 'member_businesses', [...self::BAD_SETTING, '0'], '6001');
    }

    public function test_feedback_rating(): void
    {
        $user = $this->signIn(Role::EmployerAdmin);

        $this->check($user, fn ($in) => ['POST', '/feedback', ['page_url' => url('/employer'), 'category' => 'functionality', 'severity' => 'should_fix', 'comment' => 'Synthetic.', ...$in]], 'rating', [...self::BAD_SETTING, '0', '6'], '4');
    }

    /**
     * Sends $request with each bad value of $field (refused, nothing changes),
     * then the good value (accepted, something changes). Each try is rolled back.
     *
     * @param  callable(array): array{string, string, array}  $request
     * @param  list<string>  $bad
     */
    private function check(User $user, callable $request, string $field, array $bad, string $good): void
    {
        foreach ($bad as $value) {
            $result = $this->attempt($user, $request([$field => $value]));
            $this->assertNull($result, "{$field} = ".json_encode($value)." was accepted: {$result}");
        }

        $result = $this->attempt($user, $request([$field => $good]));
        $this->assertNotNull($result, "Control: {$field} = {$good} should be accepted, so the bad values were refused for being bad.");
    }

    /** Null when nothing changed; otherwise which tables changed. */
    private function attempt(User $user, array $request): ?string
    {
        [$method, $uri, $input] = $request;
        $before = $this->snapshot();

        DB::beginTransaction();
        try {
            $status = $this->actingAs($user)->call($method, $uri, $input)->getStatusCode();
            $after = $this->snapshot();
        } finally {
            DB::rollBack();
            $this->flushSession();
        }
        $this->assertLessThan(500, $status, "{$method} {$uri} answered {$status}");

        $changed = array_keys(array_filter($after, fn ($rows, $table) => $rows != ($before[$table] ?? null), ARRAY_FILTER_USE_BOTH));

        return $changed === [] ? null : implode(', ', $changed);
    }

    private function snapshot(): array
    {
        $tables = array_diff(array_map(fn ($t) => is_array($t) ? $t['name'] : $t, Schema::getTables()), self::IGNORED_TABLES);

        return collect($tables)->mapWithKeys(fn (string $table) => [
            $table => DB::table($table)->get()->map(function ($row) use ($table) {
                $row = (array) $row;

                return $table === 'users' ? array_diff_key($row, array_flip(self::IGNORED_USER_COLUMNS)) : $row;
            })->all(),
        ])->all();
    }
}
