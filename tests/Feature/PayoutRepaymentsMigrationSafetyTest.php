<?php

namespace Tests\Feature;

use App\Models\MerchantPayout;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\RollsBackMigrations;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * The payout_repayments migration (ADR 0051) will run on the live database:
 * it must only add one empty table, and the database itself must allow one
 * open "Pay again" per payout, on SQLite and MySQL.
 */
class PayoutRepaymentsMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;
    use SeedsOnAFixedDate;

    private const MIGRATION = 'database/migrations/2026_12_24_000001_create_payout_repayments.php';

    public function test_it_only_adds_one_empty_table_and_nothing_else_changes(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->rollBackSince(self::MIGRATION);
        $this->assertFalse(Schema::hasTable('payout_repayments'));
        [$shape, $rows] = [$this->shape(), $this->allRows()];

        $this->migrateAgainBeforePaymentLimits();

        $this->assertSame([], DB::table('payout_repayments')->get()->all());
        [$shapeNow, $rowsNow] = [$this->shape(), $this->allRows()];
        unset($shapeNow['payout_repayments'], $rowsNow['payout_repayments']);
        $this->assertEquals([$shape, $rows], [$shapeNow, $rowsNow], 'No existing table, column, index, link or row changes');
        $this->artisan('ledger:check-solvency', ['--no-record' => true])->assertSuccessful();
    }

    public function test_one_open_per_payout_and_what_a_delete_does(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        [$a, $b, $c, $d] = MerchantPayout::orderBy('id')->take(4)->pluck('id')->all();
        $add = fn (int $reversed, int $payout, ?string $sent = null) => DB::transaction(fn () => DB::table('payout_repayments')
            ->insert(['reversed_payout_id' => $reversed, 'payout_id' => $payout, 'reason' => 'Example', 'request_key' => (string) Str::uuid(), 'sent_at' => $sent, 'created_at' => now(), 'updated_at' => now()]));
        $refused = function (callable $do, string $why) {
            try {
                DB::transaction($do);
            } catch (QueryException) {
                return $this->addToAssertionCount(1);
            }
            $this->fail('Allowed: '.$why);
        };

        $add($a, $b);
        $refused(fn () => $add($a, $c), 'a second open one for the same payout');
        $refused(fn () => $add($d, $b), 'the same new payout twice');
        $refused(fn () => DB::table('payout_repayments')->update(['open_payout_id' => null]), 'writing the open column');
        DB::table('payout_repayments')->update(['sent_at' => now()]);
        $add($a, $c);
        $refused(fn () => DB::table('payout_repayments')->where('payout_id', $b)->update(['sent_at' => null]), 'reopening one while another is open');
        foreach ([$a, $b, $c] as $id) {
            DB::table('credit_ledger_entries')->where('merchant_payout_id', $id)->update(['merchant_payout_id' => null]);
            $refused(fn () => DB::table('merchant_payouts')->where('id', $id)->delete(), 'deleting payout '.$id);
        }
        $this->assertSame(2, DB::table('payout_repayments')->count());
        $this->assertSame(['decided_by_user_id' => 'set null', 'payout_id' => 'refuse', 'reversed_payout_id' => 'refuse'],
            collect(Schema::getForeignKeys('payout_repayments'))->mapWithKeys(fn ($k) => [$k['columns'][0] => in_array($k['on_delete'], ['no action', 'restrict'], true) ? 'refuse' : $k['on_delete']])->sortKeys()->all());
    }

    /** @return array<string, mixed> */
    private function shape(): array
    {
        return collect($this->tables())->mapWithKeys(fn ($t) => [$t => [Schema::getColumns($t), collect(Schema::getIndexes($t))->sortBy('name')->values()->all(), collect(Schema::getForeignKeys($t))->sortBy(fn ($k) => $k['columns'][0])->values()->all()]])->all();
    }

    /** @return array<string, mixed> */
    private function allRows(): array
    {
        return collect($this->tables())->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()->map(fn ($r) => (array) $r)->sortBy(fn ($r) => json_encode($r))->values()->all()])->all();
    }

    /** @return list<string> */
    private function tables(): array
    {
        return array_values(array_diff(array_column(Schema::getTables(DB::connection()->getDriverName() === 'mysql' ? DB::getDatabaseName() : null), 'name'), ['migrations', 'form_submissions', 'payment_limit_changes', 'alert_emails', 'alert_problems', 'app_errors', 'alert_state', 'admin_audit_events', ...self::MERCHANT_CHECK_TABLES, ...self::EMPLOYER_MONTH_TABLES, 'payroll_corrections']));
    }
}
