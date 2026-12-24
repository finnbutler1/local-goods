<?php

namespace App\Http\Controllers\BidAdmin;

use App\Http\Controllers\Controller;
use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Models\Redemption;
use App\Services\BidImpactMetrics;
use App\Services\CompletedRefunds;
use App\Services\EmployerProgram;
use App\Support\CurrentOrganization;
use App\Support\StripeMode;
use Illuminate\View\View;

/**
 * The BID's view of the whole program: who takes part and how many dollars
 * stayed in the district. "Recirculated" counts cleared redemptions only,
 * net of refunds that completed (this month: completed this month; ADR 0028).
 * The merchant roster is the fictional participating merchants, never the
 * real candidates in the Merchant Eligibility Matching queue. Only the
 * page's district counts (ADR 0047 step 2): its merchants, its employers
 * and their staff.
 */
class ParticipationController extends Controller
{
    public function __invoke(CurrentOrganization $current): View
    {
        [$monthStart] = EmployerProgram::month();
        $district = $current->pageDistrict();
        $cleared = fn () => Redemption::inDistrict($district)->where('status', Redemption::STATUS_APPROVED);
        $employers = fn () => Employer::inDistrict($district);

        $roster = Merchant::inDistrict($district)->orderBy('name')
            ->withCount(['redemptions as month_visits' => fn ($q) => $q->where('status', Redemption::STATUS_APPROVED)->where('created_at', '>=', $monthStart)])
            ->withSum(['redemptions as month_cents' => fn ($q) => $q->where('status', Redemption::STATUS_APPROVED)->where('created_at', '>=', $monthStart)], 'amount_cents')
            ->withSum('ledgerEntries as owed_cents', 'amount_cents')
            // The three parts of Merchant::owedViaStripeCents().
            ->withSum(['payouts as paid_again_cents' => fn ($q) => $q->whereHas('repayment')], 'amount_cents')
            ->withSum(['payouts as unsent_stripe_cents' => fn ($q) => $q->whereIn('status', MerchantPayout::UNSENT_STATUSES)], 'amount_cents')
            ->withSum(['ledgerEntries as reversed_stripe_cents' => fn ($q) => $q->where('type', CreditLedgerEntry::TYPE_PAYOUT_REVERSED)], 'amount_cents')
            ->withMax(['payouts as last_payout_at' => fn ($q) => $q->paid()], 'paid_at')
            ->get();
        // Completed refunds come off where they completed (CompletedRefunds); display only.
        $refunds = CompletedRefunds::rows($monthStart, districtId: $district->id);
        $byMerchant = $refunds->groupBy('merchant_id')->map(fn ($rows) => (int) $rows->sum('cents'));
        $roster->each(function (Merchant $merchant) use ($byMerchant) {
            $merchant->owed_stripe_cents = (int) $merchant->unsent_stripe_cents + (int) $merchant->reversed_stripe_cents - (int) $merchant->paid_again_cents;
            $merchant->month_refunded_cents = $byMerchant->get($merchant->id, 0);
            $merchant->month_cents = (int) $merchant->month_cents - $merchant->month_refunded_cents;
        });
        $monthRefunded = (int) $refunds->sum('cents');

        return view('bid-admin.participation', [
            'bid' => $current->bid(),
            'district' => $district,
            'viewingAsPlatform' => $current->viewingAsPlatform(),
            'employers' => $employers()->count(),
            'enrolled' => Employee::whereIn('employer_id', $employers()->select('id'))->count(),
            'staff' => (int) $employers()->sum('staff_count'),
            'activeEmployees' => $cleared()->where('created_at', '>=', $monthStart)->distinct()->count('employee_id'),
            'merchants' => $roster->count(),
            'monthCents' => (int) $cleared()->where('created_at', '>=', $monthStart)->sum('amount_cents') - $monthRefunded,
            'allTimeCents' => (int) $cleared()->sum('amount_cents') - BidImpactMetrics::refundedCents($district),
            'monthRefundedCents' => $monthRefunded,
            'allTimeRefundedCents' => BidImpactMetrics::refundedCents($district),
            'heldCents' => (int) Redemption::inDistrict($district)->where('status', Redemption::STATUS_UNDER_REVIEW)->sum('amount_cents'),
            'roster' => $roster,
            'stripe' => StripeMode::active(),
            'paymentsBlocked' => StripeMode::blocked(),
            'month' => now()->setTimezone(config('fraud.timezone')),
        ]);
    }
}
