<?php

namespace Tests\Feature;

use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\PayCode;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\PayCodes;
use App\Services\RedemptionService;
use Closure;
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
 * Two $40 payments by one employee who has $40, at the same moment, on two
 * connections: two orders, or an order and a pay code a shop confirms. Exactly
 * one goes through and the balance never goes below zero. Runs only on MySQL
 * (the MySQL CI job).
 */
#[OnlyOnMysql]
class MysqlBalanceRaceTest extends TestCase
{
    use DatabaseMigrations;
    use MakesCorrections, SeedsOnAFixedDate, UsesFakeStripe;

    private const CENTS = 4000;

    private int $employee;

    private int $lastSeeded;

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

    /** @return array<string, array{0: bool, 1: string, 2: string}> with Stripe or simulated, ours, the other one */
    public static function pairs(): array
    {
        $pairs = [];
        foreach (['with Stripe' => true, 'simulated' => false] as $mode => $stripe) {
            $pairs["{$mode}: two orders"] = [$stripe, 'order', 'order'];
            $pairs["{$mode}: an order, while a shop confirms a pay code"] = [$stripe, 'order', 'code'];
            $pairs["{$mode}: a pay code, while an order is placed"] = [$stripe, 'code', 'order'];
        }

        return $pairs;
    }

    /** The other payment is saved after our first balance check and just before our first lock. */
    #[DataProvider('pairs')]
    public function test_a_payment_that_commits_just_before_our_lock_leaves_nothing_for_ours(bool $stripe, string $ours, string $theirs): void
    {
        [$pay, $payOther] = $this->start($stripe, $ours, $theirs);
        $other = null;
        $this->before(fn (string $sql) => str_contains($sql, 'for update') && str_contains($sql, 'from `employe'), function () use (&$other, $payOther) {
            $other = $payOther()->id;
        });

        $refused = $this->refusal($pay);

        $this->assertIsInt($other, 'the other payment never ran');
        $this->assertTrue($refused, 'Ours must be refused: the credits are spent');
        $this->assertOnlyOnePaid($other);
    }

    /** Ours has checked the balance and is about to be written: the other one has to wait, then finds nothing left. */
    #[DataProvider('pairs')]
    public function test_a_payment_that_arrives_after_our_balance_check_waits_and_is_then_refused(bool $stripe, string $ours, string $theirs): void
    {
        [$pay, $payOther] = $this->start($stripe, $ours, $theirs);
        $waited = null;
        $this->before(fn (string $sql) => str_starts_with($sql, 'insert into `redemptions`'), function () use (&$waited, $payOther) {
            DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                $payOther();
                $waited = false;
            } catch (QueryException $e) {
                $waited = str_contains($e->getMessage(), 'Lock wait timeout');
            }
        });

        $made = $pay();

        $this->assertNotNull($waited, 'the other payment never ran');
        $this->assertSame(0, $this->balance(), 'Never below zero');
        $this->assertTrue($waited, 'The other one must wait for ours');
        $this->assertTrue($this->refusal($payOther), 'Tried again, it must be refused');
        $this->assertOnlyOnePaid($made->id);
    }

    /** Leaves the employee exactly one payment's worth. @return array{0: Closure(): Redemption, 1: Closure(): Redemption} */
    private function start(bool $stripe, string $ours, string $theirs): array
    {
        $ledger = app(CreditLedger::class);
        if ($stripe) {
            $this->fakeStripe();
            $this->onboard();
            $this->stripePurchase(50000);
        } else {
            $ledger->payPurchase($ledger->requestPurchase(Employer::orderBy('id')->firstOrFail(), 50000, 'EXAMPLE-BALANCE-RACE'));
        }
        $employee = $this->shopper();
        $this->employee = $employee->id;
        // Every seeded payment is long before this moment, so the $75 a day limit isn't what stops anything.
        if (($spare = $employee->balanceCents()) < self::CENTS) {
            $ledger->allocate(Employer::orderBy('id')->firstOrFail(), $employee, self::CENTS - $spare);
        } elseif ($spare > self::CENTS) {
            // The rest is set aside, as a payment held for a person would.
            DB::table('credit_ledger_entries')->insert(['employee_id' => $employee->id, 'amount_cents' => self::CENTS - $spare, 'type' => CreditLedgerEntry::TYPE_REVIEW_APPROVED, 'description' => 'Example: set aside', 'created_at' => now()]);
        }
        $this->assertSame(self::CENTS, $this->balance());

        $payments = [$this->payment($ours, 'Farragut Grind'), $this->payment($theirs, 'Press Room Deli')];
        $this->lastSeeded = (int) Redemption::max('id');

        return $payments;
    }

    /** @return Closure(): Redemption */
    private function payment(string $kind, string $shop): Closure
    {
        $employee = fn () => Employee::findOrFail($this->employee);
        $merchant = fn () => Merchant::where('name', $shop)->firstOrFail();
        if ($kind === 'order') {
            return fn () => app(RedemptionService::class)->redeem($employee(), $merchant(), self::CENTS);
        }
        $code = app(PayCodes::class)->issue($employee(), $merchant(), self::CENTS)->id;

        return fn () => app(PayCodes::class)->confirm(PayCode::findOrFail($code), $merchant());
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

    private function refusal(callable $pay): bool
    {
        try {
            $pay();
        } catch (ValidationException $e) {
            return in_array(collect($e->errors())->flatten()->first(), ['That is more than the available balance.', PayCodes::NOT_ENOUGH_CREDITS], true);
        }

        return false;
    }

    private function balance(): int
    {
        return Employee::findOrFail($this->employee)->balanceCents();
    }

    private function assertOnlyOnePaid(int $id): void
    {
        $this->assertSame(0, $this->balance());
        $this->assertSame([$id], Redemption::where('id', '>', $this->lastSeeded)->pluck('id')->all());
        foreach ([CreditLedgerEntry::TYPE_REDEMPTION, CreditLedgerEntry::TYPE_MERCHANT_EARNED] as $type) {
            $this->assertSame([$id], CreditLedgerEntry::where('type', $type)->where('redemption_id', '>', $this->lastSeeded)->pluck('redemption_id')->all());
        }
    }
}
