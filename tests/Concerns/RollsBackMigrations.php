<?php

namespace Tests\Concerns;

/**
 * Migration safety tests roll a migration back and run it again. Rolling
 * back only that one fails on MySQL as soon as a later migration adds a
 * foreign key to one of its tables ("Cannot drop table ... referenced by
 * a foreign key"); SQLite lets it through while the referencing table is
 * empty. So this unwinds every later migration first, newest first, the
 * way a real rollback would, and migrateAgain() runs them all forward in
 * order. A future table that points at an older one is covered without
 * touching any test. MigrationSafetyTestsTest checks every safety test
 * uses this rather than rolling back a single path.
 */
trait RollsBackMigrations
{
    /** Rolls back $migration and every migration after it, newest first. */
    protected function rollBackSince(string $migration): void
    {
        $all = collect(glob(database_path('migrations/*.php')))->map(fn (string $path) => 'database/migrations/'.basename($path))->sort()->values();
        $this->assertContains($migration, $all, "{$migration} is not a migration");

        foreach ($all->filter(fn (string $path) => strcmp($path, $migration) >= 0)->reverse() as $path) {
            $this->artisan('migrate:rollback', ['--path' => $path])->assertSuccessful();
        }
    }

    /**
     * Puts users.role, employers.bid_id and merchants.bid_id back, filled, as before ADR 0047
     * step 11 part B dropped them: for tests about older migrations that read or write them.
     */
    protected function withRetiredColumns(): void
    {
        $this->rollBackSince('database/migrations/2026_12_20_000001_drop_legacy_role_and_bid_columns.php');
    }

    /**
     * A table => columns map without the three retired columns: they exist at any schema before
     * part B (its rollback puts them back), and DropLegacyColumnsMigrationSafetyTest checks them.
     * Also without the ledger's two ADR 0051 columns, which come from a later migration and go
     * with any older one's rollback; StripeChangesMigrationSafetyTest checks those. The same for
     * once_ref (ADR 0057), checked by OneTimeRulesMigrationSafetyTest.
     *
     * @param  array<string, list<string>>  $columns
     * @return array<string, list<string>>
     */
    protected function withoutRetiredColumns(array $columns): array
    {
        foreach (['users' => 'role', 'employers' => 'bid_id', 'merchants' => 'bid_id'] as $table => $column) {
            if (isset($columns[$table])) {
                $columns[$table] = array_values(array_diff($columns[$table], [$column]));
            }
        }

        if (isset($columns['credit_ledger_entries'])) {
            $columns['credit_ledger_entries'] = array_values(array_diff($columns['credit_ledger_entries'], ['stripe_movement_id', 'stripe_shortfall_settlement_id', 'once_ref']));
        }

        // The same for the payment limit's four (ADR 0053), checked by PaymentLimitsMigrationSafetyTest.
        if (isset($columns['redemptions'])) {
            $columns['redemptions'] = array_values(array_diff($columns['redemptions'], ['limit_reason', 'limit_payment_cents', 'limit_daily_cents', 'limit_daily_total_cents']));
        }

        return $columns;
    }

    /** migrateAgain(), stopping before the payment limits (ADR 0053): for tests that compare every table's full shape. */
    protected function migrateAgainBeforePaymentLimits(): void
    {
        $this->migrateAgain();
        $this->rollBackSince('database/migrations/2026_12_26_000001_add_payment_limits.php');
    }

    /** Runs every migration that is not applied, oldest first. */
    protected function migrateAgain(): void
    {
        $this->artisan('migrate')->assertSuccessful();
    }
}
