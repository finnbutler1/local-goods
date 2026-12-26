<?php

namespace Tests\Feature;

use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\RedemptionService;
use App\Support\PaymentLimits;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Attributes\OnlyOnMysql;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * Two $45 payments by one employee at the same moment, on two connections
 * (ADR 0053): both pass the AI, and exactly one clears. Runs only on MySQL
 * (the MySQL CI job); SqlitePaymentLimitRaceTest does the same on a file.
 */
#[OnlyOnMysql]
class MysqlPaymentLimitRaceTest extends TestCase
{
    use DatabaseMigrations;
    use MakesCorrections, SeedsOnAFixedDate, UsesFakeStripe;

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
    }

    protected function tearDown(): void
    {
        if (DB::getDefaultConnection() === 'mysql_other') {
            DB::setDefaultConnection('mysql');
        }
        DB::purge('mysql_other');
        parent::tearDown();
    }

    public static function modes(): array
    {
        return ['with Stripe (locks employer, employee, purchases)' => [true], 'simulated (locks the employee)' => [false]];
    }

    #[DataProvider('modes')]
    public function test_of_two_45_dollar_payments_at_the_same_moment_exactly_one_clears(bool $stripe): void
    {
        if ($stripe) {
            $this->fakeStripe();
            $this->onboard();
            $this->stripePurchase(50000);
        } else {
            $ledger = app(CreditLedger::class);
            $ledger->payPurchase($ledger->requestPurchase(Employer::orderBy('id')->firstOrFail(), 50000, 'EXAMPLE-LIMIT-RACE'));
        }
        $id = $this->shopper()->id;
        app(CreditLedger::class)->allocate(Employer::orderBy('id')->firstOrFail(), $this->shopper(), 20000);
        $before = $this->shopper()->balanceCents();
        $pay = fn (string $shop) => app(RedemptionService::class)->redeem(Employee::findOrFail($id), Merchant::where('name', $shop)->firstOrFail(), 4500);

        // Ours has its answer from the AI and is about to take its first lock when the other one commits, at another shop.
        $other = null;
        DB::beforeExecuting(function (string $sql, array $bindings, $connection) use (&$other, $pay) {
            if ($other === null && $connection->getName() === 'mysql' && str_contains($sql, 'for update') && str_contains($sql, 'from `employe')) {
                $other = false;
                DB::setDefaultConnection('mysql_other');
                $other = $pay('Press Room Deli')->id;
                DB::setDefaultConnection('mysql');
            }
        });
        $ours = $pay('Farragut Grind');

        $this->assertIsInt($other, 'the other payment never ran');
        $other = Redemption::findOrFail($other);
        $this->assertSame([Redemption::STATUS_APPROVED, null, 4500], [$other->status, $other->limit_reason, $other->limit_daily_total_cents]);
        $this->assertSame([Redemption::STATUS_UNDER_REVIEW, PaymentLimits::OVER_DAILY, 9000], [$ours->status, $ours->limit_reason, $ours->limit_daily_total_cents]);
        $this->assertSame([$other->id], CreditLedgerEntry::whereIn('redemption_id', [$ours->id, $other->id])->where('type', CreditLedgerEntry::TYPE_MERCHANT_EARNED)->pluck('redemption_id')->all());
        $this->assertSame($before - 9000, $this->shopper()->balanceCents(), 'Both are set aside');
    }
}
