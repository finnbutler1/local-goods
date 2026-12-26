<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\Redemption;
use App\Services\Ai\ClaudeClient;
use App\Services\CreditLedger;
use App\Services\RedemptionService;
use App\Support\PaymentLimits;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Fakes\FakeClaudeClient;
use Tests\TestCase;

/**
 * MysqlPaymentLimitRaceTest on a real SQLite file with two writers (ADR
 * 0053): both $45 payments pass the AI, one clears, and while one is being
 * recorded the other can't write.
 */
class SqlitePaymentLimitRaceTest extends TestCase
{
    use MakesCorrections, SeedsOnAFixedDate;

    private string $path;

    private string $was;

    protected function setUp(): void
    {
        parent::setUp();
        $this->was = DB::getDefaultConnection();
        $this->path = tempnam(sys_get_temp_dir(), 'lg-limit-');
        $file = array_merge(config('database.connections.sqlite'), ['database' => $this->path, 'busy_timeout' => 0, 'journal_mode' => 'wal', 'transaction_mode' => 'IMMEDIATE']);
        config(['database.connections.file_a' => $file, 'database.connections.file_b' => $file]);
        DB::setDefaultConnection('file_a');
        $this->seedOnAFixedDate();
        Artisan::call('migrate', ['--database' => 'file_a', '--force' => true]);
        $this->seed(DatabaseSeeder::class);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->was);
        DB::purge('file_a');
        DB::purge('file_b');
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->path.$suffix);
        }
        parent::tearDown();
    }

    public function test_of_two_45_dollar_payments_at_the_same_moment_exactly_one_clears(): void
    {
        $id = $this->shopper()->id;
        $pay = fn (string $shop) => app(RedemptionService::class)->redeem(Employee::findOrFail($id), Merchant::where('name', $shop)->firstOrFail(), 4500);
        $employer = Employer::orderBy('id')->firstOrFail();
        $ledger = app(CreditLedger::class);
        $ledger->payPurchase($ledger->requestPurchase($employer, 20000, 'EXAMPLE-LIMIT-RACE'));
        $ledger->allocate($employer, $this->shopper(), 20000);

        // While the AI looks at ours, the other one is checked and committed by a second writer.
        $other = null;
        $locked = null;
        $this->app->instance(ClaudeClient::class, new FakeClaudeClient(function () use (&$other, $pay) {
            if ($other === null) {
                $other = false;
                DB::setDefaultConnection('file_b');
                $other = $pay('Press Room Deli')->id;
                DB::setDefaultConnection('file_a');
            }

            return json_encode(['risk_score' => 5, 'decision' => 'clear', 'explanation' => 'Example.']);
        }));
        // And while ours is being recorded, the second writer is kept out.
        DB::listen(function ($query) use (&$locked) {
            if ($locked === null && $query->connectionName === 'file_a' && str_starts_with($query->sql, 'insert into "redemptions"')) {
                try {
                    DB::connection('file_b')->table('employees')->limit(1)->update(['updated_at' => now()]);
                    $locked = false;
                } catch (QueryException $e) {
                    $locked = str_contains($e->getMessage(), 'locked');
                }
            }
        });

        $ours = $pay('Farragut Grind');

        $this->assertIsInt($other, 'the other payment never ran');
        $this->assertTrue($locked, 'the second writer waits its turn');
        $other = Redemption::findOrFail($other);
        $this->assertSame([Redemption::STATUS_APPROVED, 4500], [$other->status, $other->limit_daily_total_cents]);
        $this->assertSame([Redemption::STATUS_UNDER_REVIEW, PaymentLimits::OVER_DAILY, 9000], [$ours->status, $ours->limit_reason, $ours->limit_daily_total_cents]);
    }
}
