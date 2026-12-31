<?php

namespace App\Services\Memberships;

use App\Models\OrganizationMembership;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * How long a removed membership is kept (ADR 0047 §6, decision 11): while
 * active, as long as the account exists; once removed, 7 years if it
 * touched money (config retention.financial_record_years), otherwise 12
 * months (retention.membership_removed_months). memberships:purge deletes
 * the rows whose time is up. Active memberships are never selected.
 *
 * "Touched money", checked over all time (when unsure, keep it 7 years):
 * 1. the login appears in any money actor column (MONEY_ACTOR_COLUMNS);
 * 2. an employee membership: the login's employee record at that employer
 *    has any ledger entry or pay code;
 * 3. an HR admin membership: that employer has any credit purchase or
 *    employer ledger entry (purchases and allocations don't record who
 *    pressed the button, so the employer's money counts);
 * 4. a merchant membership: that merchant has any redemption, payout or
 *    ledger entry.
 */
class MembershipRetention
{
    /** Columns naming the login who made or decided a money step. */
    public const MONEY_ACTOR_COLUMNS = [
        'bid_program_fee_payments.admin_note_by_user_id',
        'bid_program_fee_payments.requested_by_user_id',
        'corrections.decided_by_user_id',
        'corrections.requested_by_user_id',
        'district_program_changes.changed_by_user_id',
        'merchant_fee_changes.changed_by_user_id',
        'merchant_status_changes.changed_by_user_id',
        'operating_sweeps.decided_by_user_id',
        'partnership_changes.changed_by_user_id',
        'payment_limit_changes.changed_by_user_id',
        'payout_repayments.decided_by_user_id',
        'payroll_corrections.recorded_by_user_id',
        'redemption_decisions.decided_by_user_id',
        'redemptions.reviewed_by_user_id',
        'stripe_movements.recorded_by_user_id',
        'stripe_shortfall_settlements.decided_by_user_id',
    ];

    /** The other *_by_user_id columns, decided not to be money (MembershipRetentionTest checks the two lists cover every one). */
    public const NOT_MONEY_ACTOR_COLUMNS = [
        'contact_replies.replied_by_user_id' => 'Who replied to a contact message; no money moves (deleted with the message).',
        'credit_opt_out_changes.changed_by_user_id' => 'An employee\'s own setting; no money moves.',
        'district_signup_changes.changed_by_user_id' => 'Opening or closing a district to employer sign-up; no money moves.',
        'employee_leaving_changes.changed_by_user_id' => 'Marking someone as left or back; no money moves (credits already given stay theirs).',
        'employer_terms_acceptances.accepted_by_user_id' => 'Accepting the employer terms; no money moves (the acceptance is kept with the employer).',
        'invitations.accepted_by_user_id' => 'Who used an invite link.',
        'invitations.invited_by_user_id' => 'Who made an invite link.',
        'invitations.previous_revoked_by_user_id' => 'Who removed a membership an invite later restored.',
        'invitations.revoked_by_user_id' => 'Who revoked an invite link.',
        'merchant_change_requests.decided_by_user_id' => 'Deciding on a shop\'s new name or address; no money moves.',
        'merchant_change_requests.requested_by_user_id' => 'Asking for a new shop name or address; no money moves.',
        'merchants.district_approved_by_user_id' => 'Approving a shop for the district; no money moves.',
        'organization_memberships.created_by_user_id' => 'Who added a membership.',
        'organization_memberships.revoked_by_user_id' => 'Who removed a membership.',
        'sign_in_email_changes.cancelled_by_user_id' => 'Who stopped a change of sign-in address; no money moves.',
        'sign_in_email_changes.hr_confirmed_by_user_id' => 'The HR admin who confirmed a former employee; no money moves.',
        'sign_in_email_changes.requested_by_user_id' => 'Who asked for a change of sign-in address; no money moves.',
    ];

    public function touchedMoney(OrganizationMembership $m): bool
    {
        foreach (self::MONEY_ACTOR_COLUMNS as $column) {
            [$table, $field] = explode('.', $column);
            if (DB::table($table)->where($field, $m->user_id)->exists()) {
                return true;
            }
        }

        $organization = $m->organization_id;

        return match ($m->role->value) {
            'employee' => ($employees = DB::table('employees')->where('user_id', $m->user_id)->where('employer_id', $organization)->pluck('id')->all()) !== []
                && (DB::table('credit_ledger_entries')->whereIn('employee_id', $employees)->exists()
                    || DB::table('pay_codes')->whereIn('employee_id', $employees)->exists()),
            'employer_admin' => DB::table('credit_purchases')->where('employer_id', $organization)->exists()
                || DB::table('credit_ledger_entries')->where('employer_id', $organization)->exists(),
            'merchant' => DB::table('redemptions')->where('merchant_id', $organization)->exists()
                || DB::table('merchant_payouts')->where('merchant_id', $organization)->exists()
                || DB::table('credit_ledger_entries')->where('merchant_id', $organization)->exists(),
            default => false,
        };
    }

    public function shortCutoff(): Carbon
    {
        return now()->subMonths((int) config('retention.membership_removed_months', 12));
    }

    public function moneyCutoff(): Carbon
    {
        return now()->subYears((int) config('retention.financial_record_years', 7));
    }

    /**
     * The removed memberships whose keep period is over, by period.
     *
     * @return array{short: list<int>, money: list<int>}
     */
    public function due(): array
    {
        $due = ['short' => [], 'money' => []];
        $moneyCutoff = $this->moneyCutoff();

        $candidates = OrganizationMembership::whereNotNull('revoked_at')->where('revoked_at', '<', $this->shortCutoff())->orderBy('id')->get();
        foreach ($candidates as $m) {
            if (! $this->touchedMoney($m)) {
                $due['short'][] = $m->id;
            } elseif ($m->revoked_at->lt($moneyCutoff)) {
                $due['money'][] = $m->id;
            }
        }

        return $due;
    }
}
