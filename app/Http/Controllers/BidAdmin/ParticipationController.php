<?php

namespace App\Http\Controllers\BidAdmin;

use App\Http\Controllers\Controller;
use App\Models\CreditLedgerEntry;
use App\Models\Employee;
use App\Models\Employer;
use App\Models\Merchant;
use App\Models\MerchantPayout;
use App\Services\EmployerProgram;
use App\Services\Reports\Measures;
use App\Support\CurrentOrganization;
use App\Support\StripeMode;
use Illuminate\View\View;

/**
 * The BID's view of the whole program: who takes part and how many dollars
 * were spent, from Measures (ADR 0060): cleared payments less shop refunds.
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
        $measures = Measures::district($district);
        $rows = $measures->spending($monthStart);
        $all = $measures->totals();
        $employers = fn () => Employer::inDistrict($district);

        $roster = Merchant::inDistrict($district)->orderBy('name')
            ->withSum('ledgerEntries as owed_cents', 'amount_cents')
            // The three parts of Merchant::owedViaStripeCents().
            ->withSum(['payouts as paid_again_cents' => fn ($q) => $q->whereHas('repayment')], 'amount_cents')
            ->withSum(['payouts as unsent_stripe_cents' => fn ($q) => $q->whereIn('status', MerchantPayout::UNSENT_STATUSES)], 'amount_cents')
            ->withSum(['ledgerEntries as reversed_stripe_cents' => fn ($q) => $q->where('type', CreditLedgerEntry::TYPE_PAYOUT_REVERSED)], 'amount_cents')
            ->withMax(['payouts as last_payout_at' => fn ($q) => $q->paid()], 'paid_at')
            ->get();
        $byMerchant = $rows->groupBy('merchant_id');
        $roster->each(function (Merchant $merchant) use ($byMerchant) {
            $merchant->owed_stripe_cents = (int) $merchant->unsent_stripe_cents + (int) $merchant->reversed_stripe_cents - (int) $merchant->paid_again_cents;
            $here = $byMerchant->get($merchant->id, collect());
            $merchant->month_visits = $here->where('refund', false)->count();
            $merchant->month_refunded_cents = -(int) $here->where('refund', true)->sum('cents');
            $merchant->month_cents = (int) $here->sum('cents');
        });

        return view('bid-admin.participation', [
            'bid' => $current->bid(),
            'district' => $district,
            'viewingAsPlatform' => $current->viewingAsPlatform(),
            'employers' => $employers()->count(),
            'enrolled' => Employee::whereIn('employer_id', $employers()->select('id'))->count(),
            'staff' => (int) $employers()->sum('staff_count'),
            'activeEmployees' => $rows->where('refund', false)->pluck('employee_id')->unique()->count(),
            'merchants' => Merchant::inDistrict($district)->takingSales()->count(),
            'monthCents' => (int) $rows->sum('cents'),
            'allTimeCents' => $all['spent_cents'],
            'monthRefundedCents' => -(int) $rows->where('refund', true)->sum('cents'),
            'allTimeRefundedCents' => $measures->refundedByShopsCents(),
            'heldCents' => $measures->waiting()['cents'],
            'roster' => $roster,
            'stripe' => StripeMode::active(),
            'paymentsBlocked' => StripeMode::blocked(),
            'month' => now()->setTimezone(config('fraud.timezone')),
        ]);
    }
}
