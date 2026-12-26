<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Employee;
use App\Models\Merchant;
use App\Models\Redemption;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Attributes\OnlyOnMysql;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * Live, 2026-12-10 (RDS MySQL, cookie sessions, UTC): Farragut Grind's tab
 * asked for sales after 1962 and got `latest` 1963 with no orders, moved its
 * cursor to 1963, and that sale never popped up. Each read on MySQL's default
 * REPEATABLE READ outside a transaction sees the newest commit, and the list
 * was read before `latest`: a sale committed between the two was in one and
 * not the other. Here the sale is committed on a second connection at those
 * moments. Companion to MerchantNewOrdersTest (same moments, one connection).
 * Runs only in the MySQL CI job.
 */
#[OnlyOnMysql]
class MysqlSaleAlertRaceTest extends TestCase
{
    use DatabaseMigrations;
    use SeedsOnAFixedDate;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('A commit between two reads is only checked against MySQL.');
        }

        // As live (.ebextensions/laravel.config, config/app.php, config/database.php).
        config(['session.driver' => 'database', 'app.timezone' => 'UTC']);
        $this->assertSame('+00:00', config('database.connections.mysql.timezone'));

        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        config(['database.connections.mysql_other' => config('database.connections.mysql')]);
    }

    protected function tearDown(): void
    {
        DB::purge('mysql_other');
        parent::tearDown();
    }

    public function test_a_held_sale_committed_between_the_reads_is_listed_and_a_cleared_one_after_them_comes_next(): void
    {
        $this->signIn(Role::Merchant);
        $after = (int) Redemption::where('merchant_id', $this->grind()->id)->max('id');

        // A held sale (Redemption Fraud Detection failed closed) commits while the poll is answering.
        $held = $this->commitBefore('select max(', 1850, Redemption::STATUS_UNDER_REVIEW);
        $first = $this->poll($after);
        $this->assertNotNull($held(), 'the held sale never committed');
        $this->assertSame($held(), $first['latest']);
        $this->assertSame([$held()], array_column($first['orders'], 'id'), 'A sale in `latest` is listed in the same answer');
        $this->assertSame('waiting_for_review', $first['orders'][0]['state']);

        // A cleared sale commits just after `latest` was read: left for the next poll, not skipped.
        $cleared = $this->commitAfter('select max(', 1240, Redemption::STATUS_APPROVED);
        $second = $this->poll($first['latest']);
        $this->assertNotNull($cleared(), 'the cleared sale never committed');
        $this->assertSame($held(), $second['latest']);
        $this->assertSame([], $second['orders']);

        $third = $this->poll($second['latest']);
        $this->assertSame($cleared(), $third['latest']);
        $this->assertSame([$cleared()], array_column($third['orders'], 'id'));
        $this->assertSame('received', $third['orders'][0]['state']);
    }

    private function grind(): Merchant
    {
        return Merchant::where('name', config('demo.accounts.merchant.business'))->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function poll(int $after): array
    {
        return $this->getJson(route('merchant.orders.new', ['after' => $after, 'scope' => 'live', 'since' => now()->getTimestamp() - 180]))
            ->assertOk()->json();
    }

    /** @return callable(): ?int the committed sale's id */
    private function commitBefore(string $sql, int $cents, string $status): callable
    {
        $id = null;
        $armed = true;
        DB::beforeExecuting(function (string $query) use (&$id, &$armed, $sql, $cents, $status) {
            if ($armed && str_contains(strtolower($query), $sql)) {
                $armed = false;
                $id = $this->commitSale($cents, $status);
            }
        });

        return function () use (&$id) {
            return $id;
        };
    }

    /** @return callable(): ?int the committed sale's id */
    private function commitAfter(string $sql, int $cents, string $status): callable
    {
        $id = null;
        $armed = true;
        DB::listen(function ($query) use (&$id, &$armed, $sql, $cents, $status) {
            if ($armed && $query->connectionName === DB::getDefaultConnection() && str_contains(strtolower($query->sql), $sql)) {
                $armed = false;
                $id = $this->commitSale($cents, $status);
            }
        });

        return function () use (&$id) {
            return $id;
        };
    }

    /** A new employee purchase at Farragut Grind, committed at once on the second connection. */
    private function commitSale(int $cents, string $status): int
    {
        $at = now();

        return (int) DB::connection('mysql_other')->table('redemptions')->insertGetId([
            'employee_id' => Employee::orderBy('id')->value('id'),
            'merchant_id' => $this->grind()->id,
            'amount_cents' => $cents,
            'status' => $status,
            'channel' => Redemption::CHANNEL_TO_GO,
            'scored_by' => 'test',
            'signals' => '[]',
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }
}
