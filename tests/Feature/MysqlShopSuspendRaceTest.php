<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\Districts\DistrictRules;
use App\Services\Districts\ShopStatus;
use App\Services\PayCodes;
use App\Services\RedemptionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Attributes\OnlyOnMysql;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * A shop suspended on one connection at the very moment a sale, or a pay
 * code, is saved on another (ADR 0058). Either the suspension is first and
 * nothing is saved, or the sale is first and the suspension waits for it.
 * Runs only on MySQL (the MySQL CI job).
 */
#[OnlyOnMysql]
class MysqlShopSuspendRaceTest extends TestCase
{
    use DatabaseMigrations;
    use MakesCorrections, SeedsOnAFixedDate, UsesFakeStripe;

    private int $employee;

    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Two connections are only checked against MySQL.');
        }
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        config(['database.connections.mysql_other' => config('database.connections.mysql')]);
        $this->app->instance(ClaudeClient::class, FakeClaudeClient::verdict(5, 'clear'));
        $this->admin = User::factory()->role(Role::PlatformAdmin)->create()->id;
    }

    protected function tearDown(): void
    {
        if (DB::getDefaultConnection() === 'mysql_other') {
            DB::setDefaultConnection('mysql');
        }
        DB::purge('mysql_other');
        parent::tearDown();
    }

    /** @return array<string, array{bool, string}> */
    public static function ways(): array
    {
        return ['with Stripe: an order' => [true, 'order'], 'simulated: an order' => [false, 'order'], 'with Stripe: a pay code at the counter' => [true, 'code'], 'a new pay code' => [false, 'issue']];
    }

    /** Suspended after our first check and just before our locks: the locked read sees it. */
    #[DataProvider('ways')]
    public function test_a_suspension_just_before_the_sale_is_saved_stops_it(bool $stripe, string $way): void
    {
        $sale = $this->start($stripe, $way);
        $before = $this->counts();
        $ran = false;
        $this->before(fn (string $sql) => str_contains($sql, 'for update') && str_contains($sql, 'from `employe'), function () use (&$ran) {
            $this->suspend();
            $ran = true;
        });

        $refused = false;
        try {
            $sale();
        } catch (ValidationException $e) {
            $refused = in_array(array_merge(...array_values($e->errors())), [[DistrictRules::NOT_TAKING_SALES], [PayCodes::SHOP_NOT_TAKING_SALES]], true);
        }

        $this->assertTrue($ran, 'the suspension never ran');
        $this->assertTrue($refused, 'The sale must be refused');
        $this->assertSame($before, $this->counts(), 'Nothing was saved');
        $this->assertSame(0, PayCode::where('status', PayCode::STATUS_ACTIVE)->count(), 'No code is left open');
    }

    /** The sale has checked the shop and is being saved: the suspension waits, then happens. */
    #[DataProvider('ways')]
    public function test_a_suspension_during_the_save_waits_for_the_sale(bool $stripe, string $way): void
    {
        $sale = $this->start($stripe, $way);
        $waited = null;
        $table = $way === 'issue' ? 'insert into `pay_codes`' : 'insert into `redemptions`';
        $this->before(fn (string $sql) => str_starts_with($sql, $table), function () use (&$waited) {
            DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                $this->suspend();
                $waited = false;
            } catch (QueryException $e) {
                $waited = str_contains($e->getMessage(), 'Lock wait timeout');
            }
        });
        $before = $this->counts();

        $sale();

        $this->assertNotNull($waited, 'the suspension never ran');
        $this->assertTrue($waited, 'The suspension must wait');
        $this->assertSame($way === 'issue' ? $before[0] : $before[0] + 1, $this->counts()[0]);
        $this->suspend();
        $this->assertNotNull($this->farragut()->suspended_at);
        $this->assertSame(0, PayCode::where('status', PayCode::STATUS_ACTIVE)->count(), 'A code made a moment before is cancelled');
    }

    /** @return callable(): mixed */
    private function start(bool $stripe, string $way): callable
    {
        $ledger = app(CreditLedger::class);
        if ($stripe) {
            $this->fakeStripe();
            $this->onboard();
            $this->stripePurchase(50000);
        } else {
            $ledger->payPurchase($ledger->requestPurchase(Employer::orderBy('id')->firstOrFail(), 50000, 'EXAMPLE-SUSPEND-RACE'));
        }
        $this->employee = $this->shopper()->id;
        $ledger->allocate(Employer::orderBy('id')->firstOrFail(), $this->shopper(), 4000);
        $employee = fn () => Employee::findOrFail($this->employee);
        PayCode::where('status', PayCode::STATUS_ACTIVE)->update(['status' => PayCode::STATUS_EXPIRED]);

        if ($way === 'order') {
            return fn () => app(RedemptionService::class)->redeem($employee(), $this->farragut(), 1000);
        }
        if ($way === 'issue') {
            return fn () => app(PayCodes::class)->issue($employee(), $this->farragut(), 1000);
        }
        $code = app(PayCodes::class)->issue($employee(), $this->farragut(), 1000)->id;

        return fn () => app(PayCodes::class)->confirm(PayCode::findOrFail($code), $this->farragut());
    }

    private function suspend(): void
    {
        app(ShopStatus::class)->suspend(Merchant::where('name', config('demo.accounts.merchant.business'))->firstOrFail(), User::findOrFail($this->admin), 'Example reason.');
    }

    /** @return array{int, int} sales, and ledger lines */
    private function counts(): array
    {
        return [Redemption::count(), DB::table('credit_ledger_entries')->count()];
    }

    /** Runs $then on the second connection, once, when our connection is about to run the matching statement. */
    private function before(callable $statement, callable $then): void
    {
        $done = false;
        DB::beforeExecuting(function (string $sql, array $bindings, $connection) use (&$done, $statement, $then) {
            if (! $done && $connection->getName() === 'mysql' && $statement($sql)) {
                $done = true;
                DB::setDefaultConnection('mysql_other');
                try {
                    $then();
                } finally {
                    DB::setDefaultConnection('mysql');
                }
            }
        });
    }
}
