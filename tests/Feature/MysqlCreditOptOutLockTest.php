<?php

namespace Tests\Feature;

use App\Enums\Occasion;
use App\Exceptions\EmployeeOptedOut;
use App\Models\CreditAllocation;
use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Services\CreditLedger;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Attributes\OnlyOnMysql;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * An opt-out and a gift at the same moment (ADR 0046). CreditLedger locks the
 * employer, then the employee row, before it checks the choice; CreditOptOut
 * locks the same employee row. On MySQL: a gift waits while an opt-out holds
 * the row and is then refused, an opt-out waits while a gift holds it, and
 * the locks come in the project's order (employer, then employees). Runs only
 * in the MySQL CI job.
 */
#[OnlyOnMysql]
class MysqlCreditOptOutLockTest extends TestCase
{
    use DatabaseMigrations;
    use SeedsOnAFixedDate;

    private Employer $employer;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Row locking is only checked against MySQL.');
        }

        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->employer = Employer::firstOrFail();
        $this->employee = $this->employer->employees()->orderBy('id')->firstOrFail();
        app(CreditLedger::class)->purchase($this->employer, 100_000, 'MYSQL-OPT-OUT');
        config(['database.connections.mysql_other' => config('database.connections.mysql')]);
    }

    protected function tearDown(): void
    {
        DB::purge('mysql_other');
        parent::tearDown();
    }

    /** @return array{0: int, 1: int} */
    private function counts(): array
    {
        return [CreditAllocation::count(), CreditLedgerEntry::count()];
    }

    public function test_a_gift_waits_while_an_opt_out_holds_the_employee_and_is_then_refused(): void
    {
        $before = $this->counts();
        $other = DB::connection('mysql_other');
        $other->beginTransaction();
        $other->table('employees')->where('id', $this->employee->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            app(CreditLedger::class)->allocateMany($this->employer, [$this->employee], 500, Occasion::Recognition);
            $this->fail('The gift should have waited for the employee lock.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Lock wait timeout', $e->getMessage());
        }

        // The opt-out commits; the gift, tried again, sees it and refuses.
        $other->table('employees')->where('id', $this->employee->id)->update(['credits_opted_out_at' => now()]);
        $other->commit();

        foreach ([
            fn () => app(CreditLedger::class)->allocateMany($this->employer, [$this->employee], 500, Occasion::Recognition),
            fn () => app(CreditLedger::class)->allocate($this->employer, $this->employee, 500),
        ] as $gift) {
            $this->assertThrows($gift, EmployeeOptedOut::class);
        }
        $this->assertSame($before, $this->counts());
    }

    public function test_an_opt_out_waits_while_a_gift_holds_the_employee(): void
    {
        $blocked = null;
        // While our gift holds the employer and employee rows, a competing opt-out tries to change the employee.
        DB::beforeExecuting(function (string $sql) use (&$blocked) {
            if ($blocked !== null || ! str_starts_with($sql, 'insert into `credit_allocations`')) {
                return;
            }
            $other = DB::connection('mysql_other');
            $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                $other->table('employees')->where('id', $this->employee->id)->update(['credits_opted_out_at' => now()]);
                $blocked = false;
            } catch (QueryException $e) {
                $blocked = str_contains($e->getMessage(), 'Lock wait timeout');
            }
        });

        app(CreditLedger::class)->allocate($this->employer, $this->employee, 500);

        $this->assertTrue($blocked, 'The opt-out had to wait for the gift to commit');
        $this->assertFalse($this->employee->fresh()->hasOptedOutOfCredits());
        $this->assertSame(1, CreditAllocation::where('employee_id', $this->employee->id)->where('amount_cents', 500)->count());
    }

    public function test_the_employer_is_locked_before_the_employees_and_both_before_anything_is_written(): void
    {
        $transactions = 0;
        $sql = [];
        // Count outermost transactions only: allocateMany gives each employee through allocate,
        // whose nested transaction (a savepoint) holds every insert and must be captured too.
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) use (&$transactions) {
            if ($event->connection->transactionLevel() === 1) {
                $transactions++;
            }
        });
        DB::beforeExecuting(function (string $query) use (&$transactions, &$sql) {
            if ($transactions === 1 && DB::transactionLevel() > 0) {
                $sql[] = $query;
            }
        });

        $others = $this->employer->employees()->orderBy('id')->take(3)->get();
        app(CreditLedger::class)->allocateMany($this->employer, $others, 100, Occasion::Monthly);

        $this->assertStringContainsString('from `employers`', $sql[0] ?? '');
        $this->assertStringContainsString('for update', $sql[0] ?? '');
        $this->assertStringContainsString('from `employees`', $sql[1] ?? '');
        $this->assertStringContainsString('for update', $sql[1] ?? '');
        $firstWrite = collect($sql)->search(fn (string $q) => str_starts_with($q, 'insert'));
        $this->assertGreaterThan(1, $firstWrite);
    }
}
