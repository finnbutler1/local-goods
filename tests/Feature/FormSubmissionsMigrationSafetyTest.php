<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrations;
use Tests\Concerns\SeedsOnAFixedDate;
use Tests\TestCase;

/**
 * The form_submissions migration (ADR 0052) will run on the live database: it
 * must only add one empty table, and the database itself must refuse a key
 * used twice, on SQLite and MySQL.
 */
class FormSubmissionsMigrationSafetyTest extends TestCase
{
    use DatabaseMigrations;
    use RollsBackMigrations;
    use SeedsOnAFixedDate;

    private const MIGRATION = 'database/migrations/2026_12_25_000001_create_form_submissions.php';

    public function test_it_only_adds_one_empty_table_and_nothing_else_changes(): void
    {
        $this->seedOnAFixedDate();
        $this->seed(DatabaseSeeder::class);
        $this->rollBackSince(self::MIGRATION);
        $this->assertFalse(Schema::hasTable('form_submissions'));
        [$shape, $rows] = [$this->shape(), $this->allRows()];

        $this->migrateAgainBeforePaymentLimits();

        $this->assertSame(0, DB::table('form_submissions')->count());
        $this->assertSame([], Schema::getForeignKeys('form_submissions'));
        [$shapeNow, $rowsNow] = [$this->shape(), $this->allRows()];
        unset($shapeNow['form_submissions'], $rowsNow['form_submissions']);
        $this->assertEquals([$shape, $rows], [$shapeNow, $rowsNow], 'No existing table, column, index, link or row changes');
    }

    public function test_the_database_refuses_the_same_key_twice(): void
    {
        $row = ['key_hash' => str_repeat('a', 64), 'owner' => 'user:1', 'action' => 'order', 'fingerprint' => str_repeat('b', 64), 'status' => 'working', 'claimed_at' => now()];
        DB::table('form_submissions')->insert($row);
        $this->assertSame(1, (int) DB::table('form_submissions')->value('attempt'));

        $this->expectException(QueryException::class);
        DB::table('form_submissions')->insert(['owner' => 'user:2', 'action' => 'give-credits'] + $row);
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
        return array_values(array_diff(array_column(Schema::getTables(DB::connection()->getDriverName() === 'mysql' ? DB::getDatabaseName() : null), 'name'), ['migrations']));
    }
}
