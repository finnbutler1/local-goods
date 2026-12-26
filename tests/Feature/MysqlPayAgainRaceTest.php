<?php

namespace Tests\Feature;

use App\Models\MerchantPayout;
use App\Models\PayoutRepayment;
use App\Services\Payments\PayAgain;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Attributes\OnlyOnMysql;
use Tests\Concerns\MakesCorrections;
use Tests\Concerns\MakesDashboardRefunds;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\Concerns\UsesFakeStripe;
use Tests\TestCase;

/**
 * Two platform admins press "Pay again" on the same payout at the same moment
 * (ADR 0051). The other one's decision commits on a second connection just
 * before our lock, or just before our insert as if there were no lock. Runs
 * only in the MySQL CI job.
 */
#[OnlyOnMysql]
class MysqlPayAgainRaceTest extends TestCase
{
    use DatabaseMigrations;
    use MakesCorrections;
    use MakesDashboardRefunds;
    use SeedsOnAFixedDate;
    use UsesFakeStripe;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Locks are only checked against MySQL.');
        }
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->fakeStripe();
        $this->onboard();
        $this->newEmployer();
        config(['database.connections.mysql_other' => config('database.connections.mysql')]);
    }

    protected function tearDown(): void
    {
        DB::purge('mysql_other');
        parent::tearDown();
    }

    public static function moments(): array
    {
        return [
            'the other is still sending' => ['from `merchant_payouts`', 'for update', false],
            'the other already sent it' => ['from `merchant_payouts`', 'for update', true],
        ];
    }

    #[DataProvider('moments')]
    public function test_the_second_admin_sees_the_firsts_decision_and_nothing_is_sent_twice(string $from, string $lock, bool $sent): void
    {
        $payout = $this->reversedPayout();
        $done = $this->otherAdmin($payout, fn (string $sql) => str_contains($sql, $from) && str_contains($sql, $lock), $sent);

        $this->assertPayRefused($payout, $sent ? 'Nothing is owed again' : 'already being paid again');

        $this->assertTrue($done(), 'the other admin never ran');
        $this->assertSame([1, 1], [PayoutRepayment::count(), count($this->stripe->transfers)], 'One decision, and we sent nothing');
    }

    public function test_without_the_lock_the_database_still_refuses_the_second_one(): void
    {
        $payout = $this->reversedPayout();
        $rows = MerchantPayout::count();
        // After our lock and every check: only the unique index is left. (The other one skips our lock by not needing the row.)
        $done = $this->otherAdmin($payout, fn (string $sql) => str_starts_with($sql, 'insert into `payout_repayments`'), false, checkForeignKeys: false);

        $this->assertPayRefused($payout, 'already being paid again');

        $this->assertTrue($done(), 'the other admin never ran');
        $this->assertSame([1, 1, $rows + 1], [PayoutRepayment::count(), count($this->stripe->transfers), MerchantPayout::count()], 'Our new payout went with our refused decision');
    }

    private function reversedPayout(): MerchantPayout
    {
        $this->buy(5000);
        $this->give(5000);
        $payout = $this->spend(5000)->stripePayout;
        $this->stripe->reverseTransfer($payout->stripe_transfer_id, ['amount' => 5000], 'fake-dashboard');
        $this->postWebhook($this->reversedEvent($payout))->assertOk();

        return $payout->fresh();
    }

    private function assertPayRefused(MerchantPayout $payout, string $why): void
    {
        try {
            app(PayAgain::class)->pay($payout, 5000, 'Example reason (synthetic).', $this->admin(), (string) Str::uuid());
            $this->fail('Not refused');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($why, $e->getMessage());
        }
    }

    private function otherAdmin(MerchantPayout $payout, callable $when, bool $sent, bool $checkForeignKeys = true): callable
    {
        $done = false;
        DB::beforeExecuting(function (string $sql) use (&$done, $payout, $when, $sent, $checkForeignKeys) {
            if ($done || ! $when($sql)) {
                return;
            }
            $done = true;
            $other = DB::connection('mysql_other');
            if (! $checkForeignKeys) {
                $other->statement('SET FOREIGN_KEY_CHECKS=0');
            }
            $other->transaction(function ($other) use ($payout, $sent) {
                $at = ['created_at' => now(), 'updated_at' => now()];
                $new = $other->table('merchant_payouts')->insertGetId(['merchant_id' => $payout->merchant_id, 'amount_cents' => 5000, 'fee_cents' => 0, 'status' => $sent ? 'sent' : 'pending'] + $at);
                $other->table('payout_repayments')->insert(['reversed_payout_id' => $payout->id, 'payout_id' => $new, 'reason' => 'Example reason (synthetic).',
                    'request_key' => (string) Str::uuid(), 'sent_at' => $sent ? now() : null] + $at);
            });
        });

        return function () use (&$done) {
            return $done;
        };
    }
}
