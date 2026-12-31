<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrations;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * The payment limits migration (ADR 0053) will run on the live database: it
 * only adds one table with its first row and four empty columns, on SQLite
 * and MySQL. No existing value or balance changes.
 */
class PaymentLimitsMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;
    use SeedsOnAFixedDate;

    private const MIGRATION = 'database/migrations/2026_12_26_000001_add_payment_limits.php';

    private const COLUMNS = ['limit_reason', 'limit_payment_cents', 'limit_daily_cents', 'limit_daily_total_cents'];

    public function test_it_only_adds_and_nothing_existing_changes(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->rollBackSince(self::MIGRATION);
        $this->assertFalse(Schema::hasTable('payment_limit_changes'));
        $this->assertFalse(Schema::hasColumn('redemptions', 'limit_reason'));
        [$columns, $rows, $balances] = [Schema::getColumnListing('redemptions'), $this->allRows(), $this->balances()];
        $this->assertNotEmpty($rows['redemptions']);

        $this->migrateAgain();

        $this->assertSame([...$columns, ...self::COLUMNS], Schema::getColumnListing('redemptions'));
        $now = $this->allRows();
        $first = $now['payment_limit_changes'];
        unset($now['payment_limit_changes']);
        $now['redemptions'] = array_map(function (array $row) {
            foreach (self::COLUMNS as $column) {
                $this->assertNull($row[$column], 'Nothing is filled in on an existing payment');
                unset($row[$column]);
            }

            return $row;
        }, $now['redemptions']);
        $this->assertEquals([$rows, $balances], [$now, $this->balances()]);

        $this->assertCount(1, $first);
        $this->assertEquals([5000, 7500, null, null, 'Set when the limit was introduced.', null], [$first[0]['payment_cents'], $first[0]['daily_cents'],
            $first[0]['previous_payment_cents'], $first[0]['previous_daily_cents'], $first[0]['reason'], $first[0]['changed_by_user_id']]);
    }

    /** Without once_ref, from a later migration (OneTimeRulesMigrationSafetyTest). @return array<string, list<array<string, mixed>>> */
    private function allRows(): array
    {
        $tables = array_diff(array_column(Schema::getTables(DB::getDriverName() === 'mysql' ? DB::getDatabaseName() : null), 'name'), ['migrations', 'alert_emails', 'alert_problems', 'app_errors', 'alert_state', 'admin_audit_events', ...self::MERCHANT_CHECK_TABLES, ...self::EMPLOYER_MONTH_TABLES, 'payroll_corrections']);

        return collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->when(Schema::hasColumn($t, 'id'), fn ($q) => $q->orderBy('id'))->get()->map(fn ($r) => array_diff_key((array) $r, self::LATER_COLUMNS))->all()])->all();
    }

    /** @return array<string, mixed> */
    private function balances(): array
    {
        return ['employees' => Employee::orderBy('id')->get()->map->balanceCents()->all(), 'employers' => Employer::orderBy('id')->get()->map->balanceCents()->all(),
            'merchants' => Merchant::orderBy('id')->get()->map->payableCents()->all()];
    }
}
