<?php

namespace App\Services;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Restores the seeded demo. Only the Local Goods demo tables are cleared;
 * Laravel's own tables (users, cache, jobs, sessions, migrations) and
 * stripe_events are untouched. Demo merchants keep their Stripe test accounts.
 */
class DemoResetter
{
    /**
     * Children before parents, so foreign keys are never violated.
     */
    public const DEMO_TABLES = [
        'form_submissions',   // points at the rows below by id, so an old one would show the wrong record (ADR 0052)
        'employer_application_events',
        'employer_applications',
        'employer_terms_acceptances',
        'invitations',
        'money_checks',
        'solvency_checks',
        'demo_activity_actions',
        'demo_activity_days',
        'merchant_application_checks',
        'merchant_application_statements',
        'merchant_application_events',
        'merchant_applications',
        'merchant_change_requests',
        'merchant_status_changes',
        'partnership_changes',
        'partnerships',
        'pay_codes',
        'credit_opt_out_changes',
        'credit_ledger_entries',
        'stripe_shortfall_settlements',
        'stripe_movements',
        'stripe_changes',
        'operating_sweeps',
        'bid_program_fee_payments',
        'correction_actions',
        'correction_items',
        'corrections',
        'redemption_decisions',
        'payout_repayments',
        'merchant_payouts',
        'redemption_items',
        'payroll_corrections',
        'credit_allocations',
        'credit_purchases',
        'redemptions',
        'merchant_products',
        'merchants',
        'employee_leaving_changes',
        'employees',
        'employee_groups',
        'employers',
        'bids',
    ];

    /**
     * Demo tables a seeded demo may have no rows in, so demo:seed-if-empty
     * doesn't count them: decisions only exist once a person reviews a held
     * redemption. Items (the seed's three taxed menu orders, ADR 0027) and
     * pay codes (one used code, ADR 0026) came after the live demo was first
     * seeded, so a demo seeded before them has none, and that is fine. So did
     * corrections (ADR 0028): the live demo has none until someone asks.
     * The demo activity generator's tables (ADR 0032) fill only once it runs.
     * Sweeps (ADR 0034) exist only once a platform admin sweeps earned fees.
     * Changes made in the Stripe Dashboard and the daily check (ADR 0051) come later too.
     * Invitations (ADR 0047 step 6) exist only once someone invites, and
     * employer applications and terms acceptances (step 8) only once an
     * employer signs up. The seeded samples and shops are from before the
     * merchant checks (ADR 0058), so those four start empty too.
     */
    public const EMPTY_AFTER_SEED = ['redemption_decisions', 'redemption_items', 'pay_codes', 'corrections', 'correction_items', 'correction_actions', 'demo_activity_days', 'demo_activity_actions', 'solvency_checks', 'money_checks', 'stripe_changes', 'stripe_movements', 'stripe_shortfall_settlements', 'payout_repayments', 'operating_sweeps', 'bid_program_fee_payments', 'credit_opt_out_changes', 'invitations', 'employer_application_events', 'employer_applications', 'employer_terms_acceptances', 'form_submissions',
        'merchant_application_checks', 'merchant_application_statements', 'merchant_change_requests', 'merchant_status_changes', 'employee_leaving_changes', 'employee_groups', 'payroll_corrections'];

    /**
     * Added after the live demo was first seeded (ADR 0023): if only this
     * is empty, demo:seed-if-empty adds the menus and nothing else.
     */
    public const MENUS_TABLE = 'merchant_products';

    /**
     * Added after the live demo was first seeded (ADR 0031): if only these
     * are empty, demo:seed-if-empty adds the demo partnership and the two
     * sample applications and nothing else.
     */
    public const DISTRICT_TABLES = ['merchant_application_events', 'merchant_applications', 'partnership_changes', 'partnerships'];

    /** Stripe connection columns kept across a reset, matched by merchant name (ADR 0015). */
    private const KEPT_STRIPE_COLUMNS = [
        'stripe_account_id', 'stripe_onboarding_key', 'stripe_details_submitted',
        'stripe_payouts_enabled', 'stripe_transfers_active', 'stripe_synced_at', 'stripe_set_up_by_platform', 'stripe_tos_accepted_at',
    ];

    public const REAL_ORGANIZATIONS_EXIST = 'Reset demo is off: a real district, BID, employer or merchant exists. Nothing was changed.';

    /** The organization tables whose is_demo decides whether a reset may run (ADR 0047 step 3). */
    public const WORLD_TABLES = ['districts', 'bids', 'employers', 'merchants'];

    /** True when a real (is_demo = false) district, BID, employer or merchant exists. */
    public static function realOrganizationsExist(): bool
    {
        foreach (self::WORLD_TABLES as $table) {
            if (DB::table($table)->where('is_demo', false)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Erases and reseeds the demo tables. Refuses outright, changing
     * nothing, once any real organization exists (ADR 0047 §7): the reset
     * deletes every row of those tables, not only the demo world's.
     *
     * @throws RuntimeException
     */
    public function reset(): void
    {
        if (self::realOrganizationsExist()) {
            throw new RuntimeException(self::REAL_ORGANIZATIONS_EXIST);
        }

        DB::transaction(function () {
            // A demo merchant's Stripe test account outlives the reset, so
            // Farragut Grind doesn't need a new Express account every time.
            $stripe = DB::table('merchants')->whereNotNull('stripe_account_id')
                ->get(['name', ...self::KEPT_STRIPE_COLUMNS])->keyBy('name');

            // Memberships aren't demo data (accounts survive a reset), but these point at
            // employers and merchants about to be deleted; the seed re-adds the demo logins' (ADR 0047).
            DB::table('organization_memberships')->whereIn('organization_type', ['employer', 'merchant'])->delete();

            foreach (self::DEMO_TABLES as $table) {
                // Query-builder delete on purpose: the ledger model refuses
                // deletes, and this demo reset is the one sanctioned exception.
                DB::table($table)->delete();
            }

            if (DB::getDriverName() === 'sqlite') {
                // Restart ids at 1 so the reset demo looks like a fresh deploy.
                DB::table('sqlite_sequence')->whereIn('name', self::DEMO_TABLES)->delete();
            }
            // On MySQL ids keep counting up after a reset. Resetting them needs
            // ALTER TABLE, which silently commits this transaction midway.

            (new DatabaseSeeder)->run();

            foreach ($stripe as $name => $row) {
                DB::table('merchants')->where('name', $name)->update(array_intersect_key((array) $row, array_flip(self::KEPT_STRIPE_COLUMNS)));
            }
        });
    }
}
