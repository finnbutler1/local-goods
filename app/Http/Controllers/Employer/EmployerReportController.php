<?php

namespace App\Http\Controllers\Employer;

use App\Http\Controllers\Concerns\SendsReports;
use App\Http\Controllers\Controller;
use App\Services\Reports\EmployerReport;
use App\Services\Reports\Period;
use App\Support\CurrentOrganization;
use App\Support\HonestyLabels;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The employer's impact report (ADR 0060): the employer HR acts for now, or the demo one for a judge, without fees. */
class EmployerReportController extends Controller
{
    use SendsReports;

    public function show(Request $request, CurrentOrganization $current): View
    {
        [$report, $choices] = $this->report($request, $current);

        return $this->page($report, $choices, 'employer.reports',
            'What your credits did, for a month or a quarter. Shops and employees are counted, never named.', ['kicker' => 'Employer']);
    }

    public function csv(Request $request, CurrentOrganization $current): StreamedResponse
    {
        return $this->file($this->report($request, $current)[0]);
    }

    private function report(Request $request, CurrentOrganization $current): array
    {
        $employer = $current->employer();
        abort_if($employer === null, 403, 'No employer is linked to this login yet.');
        $reports = new EmployerReport($employer, showFees: ! $request->user()->isReadOnly());
        $choices = $reports->choices();

        return [$reports->for(Period::pick($request->query('period'), $choices, now(config('fraud.timezone'))), $this->honesty(HonestyLabels::demoForDistrict($employer->district))), $choices];
    }
}
