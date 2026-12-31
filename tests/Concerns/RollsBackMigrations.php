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
    /** The merchant checks (ADR 0058): a later migration than every other safety test's, checked by MerchantChecksMigrationSafetyTest. */
    protected const MERCHANT_CHECK_TABLES = ['merchant_application_checks', 'merchant_application_statements', 'merchant_change_requests', 'merchant_status_changes'];

    protected const MERCHANT_CHECK_COLUMNS = [
        'merchant_applications' => ['legal_name', 'licence_number', 'applicant_name', 'applicant_role', 'phone', 'location_count', 'is_franchise', 'outside_control',
            'dc_area_based', 'email_confirmed_at', 'previous_application_id', 'correction_requested_at', 'correction_note'],
        'merchant_application_events' => ['checklist'],
        'merchants' => ['legal_name', 'licence_number', 'confirmation_needed_at', 'confirmed_at', 'suspended_at', 'payouts_paused_at', 'left_at'],
    ];

    /** The pay code timings (ADR 0059), later still, checked by PayCodeTimingsMigrationSafetyTest. */
    protected const PAY_CODE_TIMINGS = ['looked_up_at', 'looked_up_by', 'check_ms'];

    /** Easier months for employers (ADR 0061), later still, checked by EmployerMonthsMigrationSafetyTest. */
    protected const EMPLOYER_MONTH_COLUMNS = [
        'employees' => ['employee_group_id', 'left_at', 'invite_email'],
        'users' => ['personal_email', 'personal_email_confirmed_at', 'personal_email_asked_at', 'sign_in_email_untrusted_at'],
    ];

    protected const EMPLOYER_MONTH_TABLES = ['employee_groups', 'employee_leaving_changes', 'sign_in_email_changes'];

    /** Residential buildings (ADR 0062), later still, checked by BuildingsMigrationSafetyTest. */
    protected const BUILDING_COLUMNS = ['kind', 'move_in_cents', 'renewal_cents', 'referral_cents'];

    /** Payroll and tax records (ADR 0065), later still, checked by PayrollTaxMigrationSafetyTest. */
    protected const PAYROLL_TAX_COLUMNS = [
        'credit_allocations' => ['tax_cover'],
        'employees' => ['payroll_number'],
        'employers' => ['other_employer_tax_bps', 'other_employee_tax_bps'],
    ];

    /** Every column a later migration than the payment limits adds to an older table, for tests that compare whole rows. */
    protected const LATER_COLUMNS = [
        'once_ref' => 1, 'legal_name' => 1, 'licence_number' => 1, 'applicant_name' => 1, 'applicant_role' => 1, 'phone' => 1, 'location_count' => 1, 'is_franchise' => 1,
        'outside_control' => 1, 'dc_area_based' => 1, 'email_confirmed_at' => 1, 'previous_application_id' => 1, 'correction_requested_at' => 1, 'correction_note' => 1,
        'checklist' => 1, 'confirmation_needed_at' => 1, 'confirmed_at' => 1, 'suspended_at' => 1, 'payouts_paused_at' => 1, 'left_at' => 1,
        'looked_up_at' => 1, 'looked_up_by' => 1, 'check_ms' => 1,
        'employee_group_id' => 1, 'invite_email' => 1, 'personal_email' => 1, 'personal_email_confirmed_at' => 1, 'personal_email_asked_at' => 1, 'sign_in_email_untrusted_at' => 1,
        'tax_cover' => 1, 'payroll_number' => 1, 'other_employer_tax_bps' => 1, 'other_employee_tax_bps' => 1,
        'kind' => 1, 'move_in_cents' => 1, 'renewal_cents' => 1, 'referral_cents' => 1,
    ];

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

        foreach (self::MERCHANT_CHECK_COLUMNS + ['pay_codes' => self::PAY_CODE_TIMINGS] + self::EMPLOYER_MONTH_COLUMNS + ['employers' => self::BUILDING_COLUMNS, 'credit_allocations' => []] as $table => $later) {
            if (isset($columns[$table])) {
                $columns[$table] = array_values(array_diff($columns[$table], $later, self::PAYROLL_TAX_COLUMNS[$table] ?? []));
            }
        }

        return $columns;
    }

    /** migrateAgain(), stopping before the payment limits (ADR 0053): for tests that compare every table's full shape. */
    protected function migrateAgainBeforePaymentLimits(): void
    {
        $this->migrateAgain();
        $this->rollBackSince('database/migrations/2026_12_26_000001_add_payment_limits.php');
    }

    /** migrateAgain(), stopping before ADR 0061's, for a test that compares every table's full shape. */
    protected function migrateAgainBeforeEmployerMonths(): void
    {
        $this->migrateAgain();
        $this->rollBackSince('database/migrations/2027_01_02_000001_add_employer_months.php');
    }

    /** migrateAgain(), stopping before ADR 0062's, for a test that compares every table's full shape. */
    protected function migrateAgainBeforeBuildings(): void
    {
        $this->migrateAgain();
        $this->rollBackSince('database/migrations/2027_01_03_000001_add_buildings.php');
    }

    /** migrateAgain(), stopping before ADR 0065's, for a test that compares every table's full shape. */
    protected function migrateAgainBeforePayrollTax(): void
    {
        $this->migrateAgain();
        $this->rollBackSince('database/migrations/2027_01_04_000001_add_payroll_tax_records.php');
    }

    /** Runs every migration that is not applied, oldest first. */
    protected function migrateAgain(): void
    {
        $this->artisan('migrate')->assertSuccessful();
    }
}
