<?php

namespace App\Support;

use App\Models\AdminAuditEvent;
use App\Models\User;
use Illuminate\Support\Facades\Route;

/**
 * One line of the audit log in words, for the Audit Log page (ADR 0056).
 * People by initials and account number, never a name or email.
 */
class AuditLineText
{
    private const LABELS = [
        'returned_to' => 'credit back to', 'each_cents' => 'each', 'total_cents' => 'total', 'amount_cents' => 'amount', 'fee_bps' => 'percent fee', 'fixed_cents' => 'fixed fee',
        'payment_cents' => 'one payment', 'daily_cents' => '24 hours', 'previous_payment_cents' => 'one payment before', 'previous_daily_cents' => '24 hours before',
        'previous_bps' => 'percent fee before', 'previous_fixed_cents' => 'fixed fee before', 'revenue_share_bps' => 'revenue share', 'previous_revenue_share_bps' => 'revenue share before',
        'ai_classification' => 'the AI had suggested', 'organization_type' => 'for', 'replaces_invite' => 'replaces invite', 'invites_revoked' => 'invites revoked with it',
        'monthly_cents' => 'each month', 'previous_monthly_cents' => 'each month before', 'user_id' => 'whose', 'first' => 'first link', 'tax_cover' => 'tax covered by',
        'other_employer_bps' => 'other employer tax', 'other_employee_bps' => 'other employee tax', 'previous_other_employer_bps' => 'other employer tax before', 'previous_other_employee_bps' => 'other employee tax before', 'remembered' => 'kept signed in on this device', 'platform_admin' => 'platform admin',
    ];

    /** Where the record itself is, with the reason given. */
    private const PAGES = [
        'redemption' => ['Payment', 'bid-admin.dashboard'], 'correction' => ['Correction', 'bid-admin.corrections'], 'operating_sweep' => ['Sweep', 'money'],
        'stripe_change' => ['Stripe change', 'stripe-changes'], 'merchant_payout' => ['Payout', 'stripe-changes'], 'credit_purchase' => ['Purchase', null],
        'bid_program_fee_payment' => ['Program fee', 'bid-admin.program-fee'], 'employer' => ['Employer', null], 'merchant' => ['Merchant', null],
        'payment_limit_change' => ['Limit change', 'admin.payment-limits'], 'merchant_fee_change' => ['Fee change', 'bid-admin.fees'],
        'partnership' => ['Partnership', 'bid-admin.partnership'], 'district' => ['District', null], 'merchant_review_decision' => ['Candidate decision', 'bid-admin.merchants'],
        'merchant_application' => ['Merchant application', 'bid-admin.applications'], 'employer_application' => ['Employer application', 'bid-admin.employer-applications'],
        'invitation' => ['Invite', 'admin.invitations'], 'organization_membership' => ['Access', null], 'user' => ['Account', null],
        'employee' => ['Employee', null], 'employee_group' => ['Group', null], 'payroll_correction' => ['Payroll correction', null], 'sign_in_email_change' => ['Sign-in move', 'admin.sign-in-moves'],
    ];

    public static function who(AdminAuditEvent $line): string
    {
        return match ($line->actor_kind) {
            AdminAuditEvent::COMMAND => 'A command on the server',
            AdminAuditEvent::DEPLOY => 'The deploy',
            AdminAuditEvent::VISITOR => 'Someone not signed in',
            default => self::person($line->actor, (int) $line->actor_user_id),
        };
    }

    /** "P.A. · account #1", or the number alone once the account is gone. */
    public static function person(?User $user, int $id): string
    {
        return ltrim(($user === null ? '' : User::initialsOf((string) $user->name).' · ').'account #'.$id, ' ·');
    }

    public static function about(AdminAuditEvent $line): ?string
    {
        return $line->subject_type === null ? null : (self::PAGES[$line->subject_type][0] ?? 'Record').' #'.$line->subject_id;
    }

    public static function page(AdminAuditEvent $line): ?string
    {
        $route = self::PAGES[$line->subject_type][1] ?? null;

        return $route !== null && Route::has($route) ? route($route) : null;
    }

    public static function details(AdminAuditEvent $line): string
    {
        $details = $line->details ?? [];
        // In the action's own order: MySQL gives a JSON object's keys back in its own.
        $details = array_replace(array_intersect_key(array_flip($line->action->fields()), $details), $details);

        return collect($details)->reject(fn ($value, string $name) => $value === null || $name === 'organization_id')
            ->map(fn ($value, string $name) => (self::LABELS[$name] ?? str_replace('_', ' ', preg_replace('/_cents$/', '', $name))).': '.self::value($name, $value))
            ->implode('; ');
    }

    private static function value(string $name, mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'yes' : 'no',
            str_ends_with($name, '_cents') => Money::format((int) $value),
            str_ends_with($name, '_bps') => MerchantFee::percent((int) $value),
            $name === 'user_id' => 'account #'.$value,
            $name === 'replaces_invite' => '#'.$value,
            is_int($value), preg_match('/^\d/', (string) $value) === 1 => (string) $value,
            default => str_replace(['_', '-'], ' ', (string) $value),
        };
    }
}
