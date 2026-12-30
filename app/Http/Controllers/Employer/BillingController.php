<?php

namespace App\Http\Controllers\Employer;

use App\Http\Controllers\Controller;
use App\Models\CreditPurchase;
use App\Models\Employer;
use App\Services\Reports\EmployerBilling;
use App\Support\CurrentOrganization;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The employer's Billing page and a receipt for each paid purchase (ADR 0061). Reads only. Another employer's purchase is a 404. */
class BillingController extends Controller
{
    public function show(Request $request): View
    {
        $billing = new EmployerBilling($employer = $this->employer());

        return view('employer.billing', ['employer' => $employer, 'totals' => $billing->totals(), 'purchases' => $billing->purchases(), 'requests' => $billing->refundRequests(),
            // Judges count as the public: no fee figures for them.
            'readOnly' => $request->user()->isReadOnly()]);
    }

    public function receipt(Request $request, CreditPurchase $creditPurchase): View
    {
        $employer = $this->employer();
        abort_unless($creditPurchase->employer_id === $employer->id && in_array($creditPurchase->status, CreditPurchase::PAID_STATUSES, true), 404);
        abort_if($request->user()->isReadOnly() && $creditPurchase->feeCents() > 0, 404);

        return view('employer.receipt', ['employer' => $employer, 'purchase' => $creditPurchase, 'receipt' => EmployerBilling::of($creditPurchase)]);
    }

    private function employer(): Employer
    {
        return app(CurrentOrganization::class)->employer() ?? abort(404);
    }
}
