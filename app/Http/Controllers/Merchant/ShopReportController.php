<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Concerns\SendsReports;
use App\Http\Controllers\Controller;
use App\Services\Reports\Period;
use App\Services\Reports\ShopReport;
use App\Support\HonestyLabels;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A shop's own report (ADR 0060): the shop this login runs, or the demo one for a judge, without fees. */
class ShopReportController extends Controller
{
    use ResolvesMerchant, SendsReports;

    public function show(Request $request): View
    {
        [$report, $choices] = $this->report($request);

        return $this->page($report, $choices, 'merchant.reports',
            'Your sales through Local Goods, for a month or a quarter, and what has been paid to you. Customers are counted, never named.', ['kicker' => 'Merchant']);
    }

    public function csv(Request $request): StreamedResponse
    {
        return $this->file($this->report($request)[0]);
    }

    private function report(Request $request): array
    {
        $merchant = $this->merchant($request);
        $reports = new ShopReport($merchant, showFees: ! $request->user()->isReadOnly());
        $choices = $reports->choices();

        return [$reports->for(Period::pick($request->query('period'), $choices, now(config('fraud.timezone'))), $this->honesty(HonestyLabels::demoForDistrict($merchant->district))), $choices];
    }
}
